import { useState, type FormEvent } from 'react';
import { ApiError, newIdempotencyKey } from '../../shared/api/client';
import { Alert } from '../../shared/components/Alert';
import { Button } from '../../shared/components/Button';
import { ErrorAlert } from '../../shared/components/ErrorAlert';
import { Spinner } from '../../shared/components/Spinner';
import { useMe } from '../../features/auth/api/auth';
import { LOCKED_ID_LABELS, usePlayerIdDocuments, useReplaceIdNumber, type LockedIdDocument, type LockedIdType } from './idDocuments';

/**
 * Pièces verrouillées d'un joueur pour le retrait Cash (V2-H13, lot 3, spec § 2.5), dans sa fiche du Super Admin.
 * Lecture avec pos.view ; changement d'un numéro avec pos.manage (Super Admin seul), code MFA du moment et motif.
 * L'écran n'est qu'un confort : le serveur revérifie tout et ne renvoie jamais le numéro complet.
 */

/** Même règle que le serveur (PosIdDocuments::normalize) : 4 à 30 lettres ou chiffres, séparateurs ignorés. */
function validNumber(value: string): boolean {
  return /^[A-Z0-9]{4,30}$/.test(value.toUpperCase().replace(/[\s\-./]/g, ''));
}

const day = (iso: string) => new Date(iso).toLocaleDateString('fr-FR');

export function PlayerIdDocumentsPanel({ userId }: { userId: string }) {
  const { data: me } = useMe();
  const canView = !!me?.permissions.includes('pos.view');
  const canChange = !!me?.permissions.includes('pos.manage');
  const documents = usePlayerIdDocuments(userId, canView);
  const [editing, setEditing] = useState<LockedIdType | null>(null);
  const [changed, setChanged] = useState<LockedIdDocument | null>(null);

  // Sans la permission, ou module PDV coupé : rien à montrer.
  if (!canView || documents.data === null) return null;

  return (
    <section className="admin-card stack" aria-labelledby="pos-id-documents-title">
      <h2 id="pos-id-documents-title" className="card-title">Pièces pour le retrait Cash</h2>
      <p className="muted small">
        Numéro enregistré au 1er retrait Cash payé avec chaque type de pièce. Le joueur ne peut plus en donner un autre ;
        seul le Super Admin peut le changer (pièce renouvelée ou perdue), jamais au guichet.
      </p>

      {documents.isPending && <div className="table-state"><Spinner /></div>}
      <ErrorAlert error={documents.error} onRetry={() => documents.refetch()} />
      {changed && (
        <Alert tone="success">
          Numéro changé : {LOCKED_ID_LABELS[changed.id_type]} ••••{changed.last4}. Le joueur a été prévenu ; un retrait déjà
          demandé avec l’ancien numéro sera refusé au guichet.
        </Alert>
      )}

      {documents.data && documents.data.length === 0 && <p className="muted">Aucune pièce enregistrée : ce joueur n’a encore retiré aucun montant en Cash.</p>}

      {documents.data && documents.data.length > 0 && (
        <ul className="stack" aria-label="Pièces enregistrées" style={{ listStyle: 'none', padding: 0, margin: 0 }}>
          {documents.data.map((doc) => (
            <li key={doc.id_type} className="stack">
              <div>
                <strong>{LOCKED_ID_LABELS[doc.id_type]}</strong> · <code>••••{doc.last4}</code>
                <span className="muted small"> · depuis le {day(doc.locked_at)}</span>
              </div>
              {canChange && editing !== doc.id_type && (
                <div>
                  <Button variant="secondary" className="btn-sm" onClick={() => { setChanged(null); setEditing(doc.id_type); }}>Changer le numéro</Button>
                </div>
              )}
              {canChange && editing === doc.id_type && (
                <ReplaceForm userId={userId} doc={doc} onDone={(d) => { setEditing(null); setChanged(d); }} onCancel={() => setEditing(null)} />
              )}
            </li>
          ))}
        </ul>
      )}
    </section>
  );
}

function ReplaceForm({ userId, doc, onDone, onCancel }: {
  userId: string; doc: LockedIdDocument; onDone: (doc: LockedIdDocument) => void; onCancel: () => void;
}) {
  const replace = useReplaceIdNumber(userId);
  const [idNumber, setIdNumber] = useState('');
  const [reason, setReason] = useState('');
  const [code, setCode] = useState('');
  // Une clé par intention : gardée après une coupure réseau, renouvelée après une réponse du serveur.
  const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
  const error = replace.error instanceof ApiError ? replace.error : null;
  const id = `pos-id-${doc.id_type}`;
  const ready = validNumber(idNumber) && reason.trim().length >= 5 && /^\d{6}$/.test(code);

  function submit(e: FormEvent) {
    e.preventDefault();
    if (!ready || replace.isPending) return;
    replace.mutate({ type: doc.id_type, idNumber, reason: reason.trim(), code, idempotencyKey }, {
      onSuccess: (d) => onDone(d),
      onError: (err) => {
        if (err instanceof ApiError && err.status !== 0) setIdempotencyKey(newIdempotencyKey());
        // Un code MFA refusé ne resert jamais.
        if (err instanceof ApiError && err.code === 'invalid_mfa_code') setCode('');
      },
    });
  }

  const fieldClass = (name: string) => ['field', error?.fieldErrors[name] && 'field-invalid'].filter(Boolean).join(' ');

  return (
    <form className="stack" onSubmit={submit} noValidate aria-label={`Changer le numéro : ${LOCKED_ID_LABELS[doc.id_type]}`}>
      {error && error.code !== 'validation_failed' && <ErrorAlert error={error} />}

      <div className={fieldClass('id_number')}>
        <label htmlFor={`${id}-number`}>Nouveau numéro complet ({LOCKED_ID_LABELS[doc.id_type]})</label>
        <input id={`${id}-number`} autoComplete="off" spellCheck={false} maxLength={40} value={idNumber}
          onChange={(e) => setIdNumber(e.target.value.toUpperCase().replace(/[^0-9A-Z\s\-./]/g, ''))} />
        <small className="muted">Recopié depuis la nouvelle pièce vue par le support. Seuls les 4 derniers caractères seront affichés.</small>
      </div>

      <div className={fieldClass('reason')}>
        <label htmlFor={`${id}-reason`}>Motif (obligatoire)</label>
        <textarea id={`${id}-reason`} rows={2} maxLength={500} value={reason} onChange={(e) => setReason(e.target.value)} />
      </div>

      <div className={['field', (error?.fieldErrors.code || error?.code === 'invalid_mfa_code') && 'field-invalid'].filter(Boolean).join(' ')}>
        <label htmlFor={`${id}-code`}>Code de votre application d’authentification</label>
        <input id={`${id}-code`} inputMode="numeric" autoComplete="one-time-code" maxLength={6} placeholder="6 chiffres" value={code}
          onChange={(e) => setCode(e.target.value.replace(/\D/g, ''))} />
        <small className="muted">Un nouveau code, affiché maintenant dans l’application (pas celui de la connexion).</small>
      </div>

      <p className="muted small">Le changement est enregistré dans le journal d’audit (numéros masqués) et le joueur reçoit une notification.</p>
      <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap' }}>
        <Button type="submit" loading={replace.isPending} disabled={!ready}>Changer le numéro</Button>
        <Button variant="ghost" disabled={replace.isPending} onClick={onCancel}>Annuler</Button>
      </div>
    </form>
  );
}
