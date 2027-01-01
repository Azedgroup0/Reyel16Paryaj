import { afterEach, describe, expect, it, vi } from 'vitest';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { mockApi, player, renderApp } from '../../test/renderApp';

afterEach(() => vi.unstubAllGlobals());

const NBSP = new RegExp(`[${String.fromCharCode(0xa0, 0x202f)}]`, 'g');
const clean = (el: Element | null) => (el?.textContent ?? '').replace(NBSP, ' ');
const htg = (minor: number) => ({ minor, currency: 'HTG' });
const page = (data: unknown[]) => ({
  data,
  links: { first: null, last: null, prev: null, next: null },
  meta: { current_page: 1, per_page: 5, total: data.length, last_page: 1, from: 1, to: data.length },
});

const methods = (online: boolean) => ({
  status: 200,
  body: { data: {
    methods: [], min_amount: htg(100_00), max_amount: htg(100_000_00),
    withdrawal: { methods: online ? [{ provider: 'plopplop', method: 'moncash', label: 'MonCash' }, { provider: 'plopplop', method: 'natcash', label: 'NatCash' }] : [], min_amount: htg(100_00), max_amount: htg(50_000_00) },
  } },
});

const kyc = (status: string, reason: string | null = null) => ({
  status: 200,
  body: { data: {
    status, verified_at: null, deposit_threshold: null, required_for_withdrawal: true,
    latest_submission: status === 'none' ? null : { id: '1', document_type: 'passport', status, submitted_at: '2026-12-20T10:00:00+00:00', decided_at: null, rejection_reason: reason },
  } },
});

const outlets = [
  { id: '1', code: 'PDV-0001', name: 'Delmas 33', address: 'Rue Delmas 33' },
  { id: '2', code: 'PDV-0002', name: 'Pétion-Ville', address: null },
];

const documents = (locked: unknown[] = []) => ({ status: 200, body: { data: { kyc_document_type: 'passport', locked } } });

const cashWithdrawal = (extra: Record<string, unknown> = {}) => ({
  reference: 'pay_01cash', provider: 'pos', status: 'requested', amount: htg(2_500_00), method: 'pos', method_label: 'Retrait en point de vente',
  recipient: '****', cancellable: true, created_at: '2026-12-31T10:00:00+00:00', completed_at: null,
  counter: { outlet: { id: '1', name: 'Delmas 33', address: 'Rue Delmas 33' }, expires_at: '2027-01-03T10:00:00+00:00', id_document: { type: 'passport', last4: '4567' }, code: '123 456 7890' },
  ...extra,
});

const base = {
  'GET /me': { status: 200, body: { data: { ...player, phone: '34123456', kyc_status: 'approved' } } },
  'GET /me/kyc': kyc('approved'),
  'GET /wallet': { status: 200, body: { data: { currency: 'HTG', balance: htg(10_000_00), status: 'active', simulated: false } } },
  'GET /wallet/transactions': { status: 200, body: page([]) },
  'GET /payments/methods': methods(true),
  'GET /payments/deposits': { status: 200, body: page([]) },
  'GET /payments/withdrawals': { status: 200, body: page([]) },
  'GET /payments/point-of-sale/outlets': { status: 200, body: { data: outlets } },
  'GET /payments/point-of-sale/id-documents': documents(),
};

/** Bouton « Retirer » sous le solde, puis le moyen choisi (si donné). */
async function openWithdrawal(method?: string) {
  await userEvent.click(await screen.findByRole('button', { name: 'Retirer' }));
  if (method) await userEvent.click(await screen.findByRole('button', { name: method }));
}

describe('retrait en espèces dans un point de vente', () => {
  it('propose MonCash, NatCash et Cash quand le module des PDV répond', async () => {
    mockApi(base);
    renderApp('/wallet');
    await openWithdrawal();

    const picker = await screen.findByRole('group', { name: 'Recevoir sur' });
    await within(picker).findByRole('button', { name: 'Cash' });
    expect(within(picker).getByRole('button', { name: 'MonCash' })).toBeInTheDocument();
    expect(within(picker).getByRole('button', { name: 'NatCash' })).toBeInTheDocument();
  });

  it("cache le bouton Cash quand le module des PDV est coupé (404), sans message d'erreur", async () => {
    mockApi(Object.fromEntries(Object.entries(base).filter(([route]) => !route.includes('point-of-sale'))));
    renderApp('/wallet');
    await openWithdrawal();

    const picker = await screen.findByRole('group', { name: 'Recevoir sur' });
    expect(within(picker).getByRole('button', { name: 'MonCash' })).toBeInTheDocument();
    expect(within(picker).queryByRole('button', { name: 'Cash' })).toBeNull();
    expect(screen.queryByRole('alert')).toBeNull();
  });

  it('propose Cash seul quand les retraits MonCash et NatCash sont fermés', async () => {
    mockApi({ ...base, 'GET /payments/methods': methods(false) });
    renderApp('/wallet');
    await openWithdrawal();

    const picker = await screen.findByRole('group', { name: 'Recevoir sur' });
    await within(picker).findByRole('button', { name: 'Cash' });
    expect(within(picker).queryByRole('button', { name: 'MonCash' })).toBeNull();
  });

  it("sans KYC : demande de vérifier l'identité avant tout", async () => {
    mockApi({ ...base, 'GET /me/kyc': kyc('none') });
    renderApp('/wallet');
    await openWithdrawal('Cash');

    expect(await screen.findByText("Vérification d'identité requise")).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Vérifier mon identité' })).toHaveAttribute('href', '/verification');
    expect(screen.queryByLabelText('Montant du retrait')).toBeNull();
  });

  it('KYC en cours : le joueur attend la validation', async () => {
    mockApi({ ...base, 'GET /me/kyc': kyc('pending') });
    renderApp('/wallet');
    await openWithdrawal('Cash');

    expect(await screen.findByText('Vérification en cours')).toBeInTheDocument();
    expect(screen.queryByLabelText('Montant du retrait')).toBeNull();
  });

  it('KYC refusé : le motif et « Renvoyer mes documents »', async () => {
    mockApi({ ...base, 'GET /me/kyc': kyc('rejected', 'photo floue') });
    renderApp('/wallet');
    await openWithdrawal('Cash');

    const alert = (await screen.findByText('Identité refusée')).closest('.alert');
    expect(clean(alert)).toContain('Motif : photo floue');
    expect(screen.getByRole('link', { name: 'Renvoyer mes documents' })).toHaveAttribute('href', '/verification');
  });

  it('demande le retrait : PDV, montant, pièce du KYC présélectionnée, puis le code affiché une fois', async () => {
    const fetchMock = mockApi({
      ...base,
      'POST /payments/withdrawals/point-of-sale': { status: 201, body: { data: {
        withdrawal: cashWithdrawal(), code: '123 456 7890', expires_at: '2027-01-03T10:00:00+00:00',
        outlet: outlets[0], id_document: { type: 'passport', last4: '4567' },
      } } },
    });
    renderApp('/wallet');
    await openWithdrawal('Cash');

    await userEvent.selectOptions(await screen.findByLabelText('Point de vente'), '1');
    await userEvent.type(screen.getByLabelText('Montant du retrait'), '2500');
    expect(screen.getByLabelText('Pièce à présenter au guichet')).toHaveValue('passport');
    await userEvent.type(screen.getByLabelText('Numéro : Passeport'), 'rd-123 4567');
    await userEvent.click(screen.getByRole('button', { name: 'Obtenir mon code de retrait' }));

    expect(await screen.findByLabelText('Code de retrait')).toHaveTextContent('123 456 7890');
    expect(clean(screen.getByText('Retrait demandé').closest('.alert'))).toContain('Delmas 33');
    expect(screen.getByText('Pièce à présenter : Passeport ••••4567')).toBeInTheDocument();

    const post = fetchMock.mock.calls.find(([u, init]) => String(u).endsWith('/payments/withdrawals/point-of-sale') && init?.method === 'POST')!;
    expect(JSON.parse(String(post[1]!.body))).toEqual({ outlet_id: 1, amount_minor: 250000, id_type: 'passport', id_number: 'RD1234567' });
    // Pas d'Idempotency-Key : le serveur garderait sinon la réponse, donc le code en clair.
    expect(new Headers(post[1]!.headers).get('Idempotency-Key')).toBeNull();
    expect(JSON.stringify({ ...localStorage })).not.toContain('1234567890');
  });

  it('numéro verrouillé : affiché masqué, un autre numéro est refusé avant envoi', async () => {
    mockApi({ ...base, 'GET /payments/point-of-sale/id-documents': documents([{ id_type: 'passport', last4: '4567', locked_at: '2026-12-24T10:00:00+00:00' }]) });
    renderApp('/wallet');
    await openWithdrawal('Cash');

    await userEvent.selectOptions(await screen.findByLabelText('Point de vente'), '2');
    await userEvent.type(screen.getByLabelText('Montant du retrait'), '500');
    const number = screen.getByLabelText('Numéro : Passeport');
    expect(screen.getByText(/Numéro enregistré : Passeport ••••4567/)).toBeInTheDocument();

    await userEvent.type(number, 'AB99990000');
    expect(screen.getByText("Ce n'est pas le numéro enregistré (Passeport ••••4567).")).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Obtenir mon code de retrait' })).toBeDisabled();

    await userEvent.clear(number);
    await userEvent.type(number, 'RD1234567');
    expect(screen.getByRole('button', { name: 'Obtenir mon code de retrait' })).toBeEnabled();
  });

  it('refus du serveur id_document_locked : message clair en français', async () => {
    mockApi({
      ...base,
      'POST /payments/withdrawals/point-of-sale': { status: 409, body: { error: { code: 'id_document_locked', message: 'Autre numéro.', details: { id_type: 'passport', last4: '4567' } } } },
    });
    renderApp('/wallet');
    await openWithdrawal('Cash');

    await userEvent.selectOptions(await screen.findByLabelText('Point de vente'), '1');
    await userEvent.type(screen.getByLabelText('Montant du retrait'), '500');
    await userEvent.type(screen.getByLabelText('Numéro : Passeport'), 'ZZ0000');
    await userEvent.click(screen.getByRole('button', { name: 'Obtenir mon code de retrait' }));

    const alert = (await screen.findByText('Numéro de pièce différent')).closest('.alert');
    expect(clean(alert)).toContain('••••4567');
  });

  it('« Mes derniers retraits » montre le code, la pièce masquée et Annuler tant que le retrait attend', async () => {
    const fetchMock = mockApi({
      ...base,
      'GET /payments/withdrawals': { status: 200, body: page([cashWithdrawal()]) },
      'POST /payments/withdrawals/pay_01cash/cancel': { status: 200, body: { data: cashWithdrawal({ status: 'cancelled', cancellable: false, counter: null }) } },
    });
    renderApp('/wallet');
    await openWithdrawal();

    const row = (await screen.findByText('Cash · Delmas 33')).closest('li')!;
    expect(clean(row)).toContain('Code : 123 456 7890');
    expect(clean(row)).toContain('Pièce : Passeport ••••4567');
    expect(clean(row)).toContain('En attente au guichet');
    await userEvent.click(within(row).getByRole('button', { name: 'Annuler' }));
    expect(fetchMock.mock.calls.some(([u, init]) => String(u).endsWith('/payments/withdrawals/pay_01cash/cancel') && init?.method === 'POST')).toBe(true);
  });
});
