import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { api, ApiError, type Envelope } from '../../shared/api/client';

/** API des pièces verrouillées d'un joueur (retrait Cash, V2-H13 lot 3), côté Super Admin. */

export type LockedIdType = 'passport' | 'driving_licence' | 'cin';

export type LockedIdDocument = { id_type: LockedIdType; last4: string; locked_at: string };

export const LOCKED_ID_LABELS: Record<LockedIdType, string> = {
  passport: 'Passeport',
  driving_licence: 'Permis de conduire',
  cin: 'Carte d’identification nationale (CIN)',
};

const documentsKey = (userId: string) => ['admin', 'pos', 'players', userId, 'id-documents'] as const;

/** Pièces verrouillées ; null si le module PDV est coupé (404). */
export function usePlayerIdDocuments(userId: string, enabled: boolean) {
  return useQuery({
    queryKey: documentsKey(userId),
    enabled,
    retry: false,
    queryFn: async ({ signal }) => {
      try {
        return (await api<Envelope<LockedIdDocument[]>>(`/admin/pos/players/${userId}/id-documents`, { signal })).data;
      } catch (error) {
        if (error instanceof ApiError && error.status === 404) return null;
        throw error;
      }
    },
  });
}

export function useReplaceIdNumber(userId: string) {
  const queryClient = useQueryClient();
  return useMutation({
    mutationFn: async (input: { type: LockedIdType; idNumber: string; reason: string; code: string; idempotencyKey: string }) =>
      (await api<Envelope<LockedIdDocument>>(`/admin/pos/players/${userId}/id-documents/${input.type}`, {
        method: 'PUT', body: { id_number: input.idNumber, reason: input.reason, code: input.code }, idempotencyKey: input.idempotencyKey,
      })).data,
    onSettled: () => queryClient.invalidateQueries({ queryKey: documentsKey(userId) }),
  });
}
