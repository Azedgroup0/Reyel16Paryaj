import { formatMoney } from '../../../shared/format/money';
import { OPERATION_LABELS } from '../labels';
import type { PosOperation } from '../api/pos';
import { PRINT_PROFILE_LABELS, type OutletAuditEntry, type PrintProfile } from './api';

/**
 * Détails d'une entrée de l'audit du PDV, en clair pour l'Admin PDV : libellés français à la place des clés techniques,
 * montants en gourdes à la place des centimes, valeurs traduites (statut, profil d'impression, opérations).
 * Rien n'est recalculé : on présente ce que le serveur a enregistré.
 */

/** Libellés des champs que le serveur écrit dans before / after pour les événements visibles de l'Admin PDV. */
const FIELD_LABELS: Record<string, string> = {
  code: 'Code',
  name: 'Nom',
  address: 'Adresse',
  status: 'Statut',
  print_profile: 'Impression',
  operations: 'Opérations',
  user_id: 'Caissier',
  cashier_id: 'Caissier',
  amount_minor: 'Montant',
  opening_float_minor: 'Fonds de caisse',
  previous_counted_minor: 'Compté à la fermeture précédente',
  opening_difference_minor: 'Écart à l’ouverture',
  counted_minor: 'Espèces comptées',
  expected_minor: 'Espèces attendues',
  difference_minor: 'Écart',
  tolerance_minor: 'Tolérance',
  opening_alert: 'Alerte d’écart à l’ouverture',
  close_alert: 'Alerte d’écart',
};

/** Déjà affichés ailleurs dans la ligne (référence), ou sans intérêt pour l'Admin PDV (devise, numéro interne de session). */
const HIDDEN_FIELDS = new Set(['reference', 'currency', 'session_id']);

/** Montants signés : un écart se lit avec son signe (+ ou −). */
const SIGNED_FIELDS = new Set(['difference_minor', 'opening_difference_minor']);

const REGISTER_STATUS: Record<string, string> = { active: 'Active', inactive: 'Inactive' };
const OUTLET_STATUS: Record<string, string> = {
  inactive: 'Pas encore ouvert',
  active: 'Ouvert',
  suspended: 'Suspendu',
  closed: 'Fermé définitivement',
};

type Context = { action: string; currency: string; staffName: (id: string) => string | null };

function display(key: string, value: unknown, ctx: Context): string {
  if (value === null || value === undefined || value === '') return '—';
  if (key.endsWith('_minor') && typeof value === 'number') {
    return formatMoney({ minor: value, currency: ctx.currency }, 'fr-FR', { signed: SIGNED_FIELDS.has(key) });
  }
  if (typeof value === 'boolean') return value ? 'Oui' : 'Non';
  if (key === 'status' && typeof value === 'string') {
    const labels = ctx.action.startsWith('pos.outlet_') ? OUTLET_STATUS : REGISTER_STATUS;
    return labels[value] ?? value;
  }
  if (key === 'print_profile' && typeof value === 'string') return PRINT_PROFILE_LABELS[value as PrintProfile] ?? value;
  if (key === 'operations' && Array.isArray(value)) {
    return value.length === 0 ? 'Aucune' : value.map((op) => OPERATION_LABELS[op as PosOperation] ?? String(op)).join(', ');
  }
  if ((key === 'user_id' || key === 'cashier_id') && (typeof value === 'number' || typeof value === 'string')) {
    return ctx.staffName(String(value)) ?? `n° ${value}`;
  }
  return typeof value === 'object' ? JSON.stringify(value) : String(value);
}

/**
 * Une ligne par champ : « Libellé : valeur » pour une création ou un retrait, « Libellé : avant → après » pour un
 * changement. Les champs inchangés d'une modification ne sont pas répétés.
 */
export function auditDetails(entry: OutletAuditEntry, currency: string, staffName: (id: string) => string | null): string[] {
  const before = entry.before ?? {};
  const after = entry.after ?? {};
  const ctx: Context = { action: entry.action, currency, staffName };
  const keys = [...new Set([...Object.keys(before), ...Object.keys(after)])].filter((k) => !HIDDEN_FIELDS.has(k));
  const both = (k: string) => k in before && k in after;
  const same = (k: string) => JSON.stringify(before[k]) === JSON.stringify(after[k]);
  // Modification : seuls les champs changés ; si rien n'a changé, on garde tout plutôt qu'une ligne vide.
  const shown = keys.some((k) => both(k) && !same(k)) ? keys.filter((k) => !both(k) || !same(k)) : keys;

  return shown.map((k) => {
    const label = FIELD_LABELS[k] ?? k;
    if (both(k) && !same(k)) return `${label} : ${display(k, before[k], ctx)} → ${display(k, after[k], ctx)}`;
    return `${label} : ${display(k, k in after ? after[k] : before[k], ctx)}`;
  });
}
