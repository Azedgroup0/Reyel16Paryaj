import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { ApiError, api, type Envelope } from '../../../shared/api/client';
import type { Withdrawal } from './withdrawals';

/**
 * Retrait en espèces dans un point de vente, côté joueur (V2-H13, spec PDV « Parcours révisé le 23/12 ») :
 * GET /payments/point-of-sale/outlets, GET /payments/point-of-sale/id-documents, POST /payments/withdrawals/point-of-sale.
 * Module des PDV coupé : ces routes répondent 404 et le bouton « Cash » n'est pas proposé.
 */
export type CashOutlet = { id: string; code: string; name: string; address: string | null };

/** Pièces acceptées au guichet (jamais la carte NIF). */
export type CashIdType = 'passport' | 'driving_licence' | 'cin';

export const CASH_ID_TYPES: { value: CashIdType; label: string }[] = [
  { value: 'passport', label: 'Passeport' },
  { value: 'driving_licence', label: 'Permis de conduire' },
  { value: 'cin', label: "Carte d'identification nationale (CIN)" },
];

export const CASH_ID_LABELS = Object.fromEntries(CASH_ID_TYPES.map((t) => [t.value, t.label])) as Record<CashIdType, string>;

export type CashIdDocuments = {
  /** Type de la pièce du KYC, présélectionnée ; null si ce n'est pas une pièce acceptée au guichet. */
  kyc_document_type: CashIdType | null;
  /** Numéros verrouillés par type après un retrait cash payé (4 derniers caractères seulement). */
  locked: { id_type: CashIdType; last4: string; locked_at: string }[];
};

/** Réponse de la demande : le code n'est renvoyé qu'ici, une seule fois (jamais gardé par l'écran). */
export type CashWithdrawalResult = {
  withdrawal: Withdrawal;
  code: string;
  expires_at: string;
  outlet: CashOutlet;
  id_document: { type: CashIdType; last4: string };
};

const OUTLETS_KEY = ['point-of-sale', 'outlets'] as const;
const DOCUMENTS_KEY = ['point-of-sale', 'id-documents'] as const;

/** PDV ouverts ; null si le module des PDV est coupé (404), pour cacher le bouton « Cash » sans afficher d'erreur. */
export function useCashOutlets() {
  return useQuery({
    queryKey: OUTLETS_KEY,
    queryFn: async ({ signal }) => {
      try {
        return (await api<Envelope<CashOutlet[]>>('/payments/point-of-sale/outlets', { signal })).data;
      } catch (e) {
        if (e instanceof ApiError && e.status === 404) return null;
        throw e;
      }
    },
    retry: false,
  });
}

export function useCashIdDocuments(enabled: boolean) {
  return useQuery({
    queryKey: DOCUMENTS_KEY,
    queryFn: async ({ signal }) => (await api<Envelope<CashIdDocuments>>('/payments/point-of-sale/id-documents', { signal })).data,
    enabled,
  });
}

/**
 * Demande d'un retrait cash. Sans en-tête Idempotency-Key, c'est voulu : le serveur garderait sinon la réponse, donc
 * le code en clair. Le double clic est arrêté par la règle « un seul retrait en cours » (409).
 */
export function useRequestCashWithdrawal() {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: async (input: { outletId: string; amountMinor: number; idType: CashIdType; idNumber: string }) =>
      (await api<Envelope<CashWithdrawalResult>>('/payments/withdrawals/point-of-sale', {
        method: 'POST',
        body: { outlet_id: Number(input.outletId), amount_minor: input.amountMinor, id_type: input.idType, id_number: input.idNumber },
      })).data,
    onSettled: () => {
      void queryClient.invalidateQueries({ queryKey: ['withdrawals'] });
      void queryClient.invalidateQueries({ queryKey: ['wallet'] });
      void queryClient.invalidateQueries({ queryKey: DOCUMENTS_KEY });
    },
  });
}

/** Numéro tel que le serveur le compare : sans espaces, tirets, points ni barres, en majuscules ; null s'il n'est pas valable. */
export function normalizeIdNumber(value: string): string | null {
  const clean = value.replace(/[\s\-./]+/g, '').toUpperCase();
  return /^[A-Z0-9]{4,30}$/.test(clean) ? clean : null;
}

/** « 2027-01-02T15:00:00+00:00 » → « 02/01/2027 10:00 » (heure du téléphone). */
export const formatDateTime = (iso: string) => new Date(iso).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });

/** « Passeport ••••1234 » : pièce avec son numéro masqué (seuls les 4 derniers caractères sont connus). */
export const maskedIdDocument = (type: string, last4: string) => `${CASH_ID_LABELS[type as CashIdType] ?? type} ••••${last4}`;
