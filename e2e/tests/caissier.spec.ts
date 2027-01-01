import { expect, test, type Page } from '@playwright/test';
import { artisan } from '../support/artisan';
import { freshTotp } from '../support/totp';

/**
 * Parcours du caissier au point de vente (V2-H23, spec § 2 et § 14.3) : connexion avec MFA, ouverture de session,
 * dépôt, lecture d'un code de retrait, déconnexion après inactivité (la session de caisse reste ouverte), fermeture.
 * Données neuves à chaque exécution (pos:e2e-fixture) ; module allumé dans l'environnement du test (PDV_ENABLED).
 */
type Fixture = {
  outlet_id: number;
  register_id: number;
  cashier: { email: string; password: string; mfa_secret: string };
  customer_phone: string;
  withdrawal_code: string;
};

const IDLE_MINUTES = 15; // idle_logout_minutes par défaut (PosSettings)

async function keypad(page: Page, label: string, digits: string) {
  const pad = page.getByRole('group', { name: label });
  for (const digit of digits) await pad.getByRole('button', { name: digit, exact: true }).click();
}

async function signIn(page: Page, cashier: Fixture['cashier']) {
  await page.getByLabel('Téléphone ou email').fill(cashier.email);
  await page.getByLabel('Mot de passe', { exact: true }).fill(cashier.password);
  await page.getByRole('button', { name: 'Se connecter' }).click();
  await page.getByLabel('Code de vérification').fill(await freshTotp(cashier.mfa_secret));
  await page.getByRole('button', { name: 'Vérifier' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Choisissez votre caisse' })).toBeVisible();
  await page.getByRole('link', { name: /Caisse 1/ }).click();
}

test('session, dépôt, code de retrait, inactivité puis fermeture au guichet', async ({ page }) => {
  const fixture = JSON.parse(artisan('pos:e2e-fixture').trim().split('\n').pop() ?? '') as Fixture;
  const registerUrl = `/pos/outlets/${fixture.outlet_id}/registers/${fixture.register_id}`;

  // Horloge du navigateur seulement (minuteur d'inactivité) ; le serveur et les codes MFA restent à l'heure réelle.
  await page.clock.install();
  await page.goto('/pos/login');

  await test.step('connexion avec MFA puis ouverture de session (2 000 HTG)', async () => {
    await signIn(page, fixture.cashier);
    await keypad(page, 'Fonds d’ouverture', '2000');
    await page.getByRole('button', { name: 'Ouvrir la session' }).click();
    await expect(page.getByRole('region', { name: 'Session ouverte' })).toBeVisible();
  });

  await test.step('dépôt de 750 HTG après confirmation du compte par le client', async () => {
    await page.getByRole('link', { name: 'Dépôt' }).click();
    await keypad(page, 'Téléphone du client', fixture.customer_phone);
    await page.getByRole('button', { name: 'Chercher le compte' }).click();

    const confirmation = page.getByRole('region', { name: 'Confirmation du client' });
    await expect(confirmation.getByText('Marie E.')).toBeVisible();
    await confirmation.getByRole('button', { name: 'Oui, c’est bien son compte' }).click();

    await keypad(page, 'Montant du dépôt', '750');
    await page.getByRole('button', { name: 'Continuer' }).click();
    await expect(page.getByRole('heading', { name: 'Vérifiez avant de confirmer' })).toBeVisible();
    await page.getByRole('button', { name: 'Confirmer le dépôt' }).click();
    await expect(page.getByText('Le compte du client est crédité.')).toBeVisible();
  });

  await test.step('lecture d\'un code de retrait : pièce à vérifier, paiement pas encore ouvert', async () => {
    await page.goto(registerUrl);
    await page.getByRole('link', { name: 'Retrait' }).click();
    await keypad(page, 'Code de retrait', fixture.withdrawal_code);
    await page.getByRole('button', { name: 'Lire le code' }).click();
    const check = page.getByRole('region', { name: 'Vérification du retrait' });
    await expect(check.getByRole('heading', { name: 'Vérifiez la pièce d’identité' })).toBeVisible();
    await expect(check.getByText(/1\s?500,00\s?HTG/)).toBeVisible();
    await expect(check.getByText('Marie Essai')).toBeVisible();
    // « Payer le retrait » attend le circuit de retrait (V2-H12, 2e partie) : affiché mais inactif.
    await expect(page.getByRole('button', { name: 'Payer le retrait' })).toBeDisabled();
  });

  await test.step('sans activité : avertissement, puis retour à la connexion, session gardée', async () => {
    await page.clock.fastForward(`${IDLE_MINUTES - 1}:30`);
    await expect(page.getByRole('alertdialog', { name: 'Toujours là ?' })).toBeVisible();

    await page.clock.fastForward('00:45');
    await expect(page).toHaveURL(/\/pos\/login$/);
    await expect(page.getByText('Caisse déconnectée')).toBeVisible();
    // L'écran est vidé : plus rien du client ni du retrait.
    await expect(page.getByText('Vérifiez la pièce d’identité')).toHaveCount(0);

    await signIn(page, fixture.cashier);
    await expect(page.getByRole('region', { name: 'Session ouverte' })).toBeVisible();
  });

  await test.step('fermeture : 2 750 HTG comptés, caisse équilibrée', async () => {
    await page.getByRole('button', { name: 'Fermer la session' }).click();
    const closing = page.getByRole('region', { name: 'Fermer la session' });
    await keypad(page, 'Espèces comptées', '2750');
    await closing.getByRole('button', { name: 'Fermer la session' }).click();

    const closed = page.getByRole('region', { name: 'Session fermée' });
    await expect(closed.getByText('Caisse équilibrée')).toBeVisible();
    await expect(closed.getByText(/2\s?750,00\s?HTG/).first()).toBeVisible();
  });
});
