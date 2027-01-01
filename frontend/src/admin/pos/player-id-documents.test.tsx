import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, player, renderApp } from '../../test/renderApp';

afterEach(() => vi.unstubAllGlobals());

const me = (permissions: string[]) => ({
  status: 200,
  body: { data: { ...player, id: '2', name: 'Super Admin', is_admin: true, roles: ['super_admin'], permissions: ['dashboard.view', 'users.view', ...permissions], mfa: { enabled: true, verified: true, required: true } } },
});

const account = {
  id: '7', name: 'Ana Joueuse', phone: '34123456', email: 'ana@example.com', status: 'active', status_changed_at: null, is_admin: false,
  created_at: '2026-10-01T12:00:00+00:00', last_login_at: '2026-10-14T09:30:00+00:00', max_stake_minor: null, kyc_status: 'approved', roles: [], mfa_enabled: false,
};

const locked = [
  { id_type: 'passport', last4: '4567', locked_at: '2026-12-24T10:00:00+00:00' },
  { id_type: 'cin', last4: '5678', locked_at: '2026-12-26T10:00:00+00:00' },
];

const headers = (init?: RequestInit) => (init?.headers ?? {}) as Record<string, string>;

describe('pièces pour le retrait Cash dans la fiche joueur (V2-H13, lot 3)', { timeout: 15_000 }, () => {
  it('le Super Admin change un numéro avec son code MFA et un motif', async () => {
    let put: RequestInit | undefined;
    mockApi({
      'GET /me': me(['pos.view', 'pos.manage']),
      'GET /admin/users/7': { status: 200, body: { data: account } },
      'GET /admin/pos/players/7/id-documents': { status: 200, body: { data: locked } },
      'PUT /admin/pos/players/7/id-documents/passport': (init) => {
        put = init;
        return { status: 200, body: { data: { id_type: 'passport', last4: '4321', locked_at: '2027-01-01T10:00:00+00:00' } } };
      },
    });

    renderApp('/admin/users/7');

    const panel = await screen.findByRole('region', { name: 'Pièces pour le retrait Cash' });
    expect(await within(panel).findByText('••••4567')).toBeInTheDocument();
    expect(within(panel).getByText('••••5678')).toBeInTheDocument();

    await userEvent.click(within(panel).getAllByRole('button', { name: 'Changer le numéro' })[0]);
    const form = within(panel).getByRole('form', { name: 'Changer le numéro : Passeport' });
    const submit = within(form).getByRole('button', { name: 'Changer le numéro' });
    expect(submit).toBeDisabled();

    await userEvent.type(within(form).getByLabelText(/Nouveau numéro complet/), 'rd 765-4321');
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Passeport renouvelé');
    await userEvent.type(within(form).getByLabelText(/application d’authentification/), '123456');
    await userEvent.click(submit);

    expect(await within(panel).findByText(/Numéro changé : Passeport ••••4321/)).toBeInTheDocument();
    expect(JSON.parse(String(put?.body))).toEqual({ id_number: 'RD 765-4321', reason: 'Passeport renouvelé', code: '123456' });
    expect(headers(put)['Idempotency-Key']).toMatch(/^[0-9a-f-]{36}$/);
  });

  it('un code MFA refusé est vidé et le message s’affiche', async () => {
    mockApi({
      'GET /me': me(['pos.view', 'pos.manage']),
      'GET /admin/users/7': { status: 200, body: { data: account } },
      'GET /admin/pos/players/7/id-documents': { status: 200, body: { data: locked.slice(0, 1) } },
      'PUT /admin/pos/players/7/id-documents/passport': { status: 422, body: { error: { code: 'invalid_mfa_code', message: 'Code de vérification invalide.' } } },
    });

    renderApp('/admin/users/7');

    const panel = await screen.findByRole('region', { name: 'Pièces pour le retrait Cash' });
    await userEvent.click(await within(panel).findByRole('button', { name: 'Changer le numéro' }));
    const form = within(panel).getByRole('form', { name: 'Changer le numéro : Passeport' });
    await userEvent.type(within(form).getByLabelText(/Nouveau numéro complet/), 'RD7654321');
    await userEvent.type(within(form).getByLabelText('Motif (obligatoire)'), 'Passeport renouvelé');
    const code = within(form).getByLabelText(/application d’authentification/);
    await userEvent.type(code, '000000');
    await userEvent.click(within(form).getByRole('button', { name: 'Changer le numéro' }));

    expect(await within(form).findByText('Code de vérification invalide.')).toBeInTheDocument();
    expect(code).toHaveValue('');
  });

  it('avec pos.view seulement : lecture, sans bouton de changement', async () => {
    mockApi({
      'GET /me': me(['pos.view']),
      'GET /admin/users/7': { status: 200, body: { data: account } },
      'GET /admin/pos/players/7/id-documents': { status: 200, body: { data: locked } },
    });

    renderApp('/admin/users/7');

    const panel = await screen.findByRole('region', { name: 'Pièces pour le retrait Cash' });
    expect(await within(panel).findByText('••••4567')).toBeInTheDocument();
    expect(within(panel).queryByRole('button', { name: 'Changer le numéro' })).not.toBeInTheDocument();
  });

  it('aucune pièce enregistrée : un message simple', async () => {
    mockApi({
      'GET /me': me(['pos.view', 'pos.manage']),
      'GET /admin/users/7': { status: 200, body: { data: account } },
      'GET /admin/pos/players/7/id-documents': { status: 200, body: { data: [] } },
    });

    renderApp('/admin/users/7');

    expect(await screen.findByText(/Aucune pièce enregistrée/)).toBeInTheDocument();
  });

  it('caché sans pos.view', async () => {
    const fetchMock = mockApi({
      'GET /me': me([]),
      'GET /admin/users/7': { status: 200, body: { data: account } },
    });

    renderApp('/admin/users/7');

    expect(await screen.findByRole('heading', { name: 'Informations du compte' })).toBeInTheDocument();
    expect(screen.queryByRole('region', { name: 'Pièces pour le retrait Cash' })).not.toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([u]) => String(u).includes('/id-documents'))).toBe(false);
  });

  it('caché quand le module PDV est coupé (404)', async () => {
    const fetchMock = mockApi({
      'GET /me': me(['pos.view', 'pos.manage']),
      'GET /admin/users/7': { status: 200, body: { data: account } },
    });

    renderApp('/admin/users/7');

    await waitFor(() => expect(fetchMock.mock.calls.some(([u]) => String(u).includes('/id-documents'))).toBe(true));
    await waitFor(() => expect(screen.queryByRole('region', { name: 'Pièces pour le retrait Cash' })).not.toBeInTheDocument());
    expect(screen.getByRole('heading', { name: 'Informations du compte' })).toBeInTheDocument();
  });
});
