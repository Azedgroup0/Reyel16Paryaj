import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { ApiError, newIdempotencyKey } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { Button } from '../../../shared/components/Button';
import { Spinner } from '../../../shared/components/Spinner';
import { TextField } from '../../../shared/components/TextField';
import { formatMoney } from '../../../shared/format/money';
import {
  canOperate, useCurrentSession, usePayWithdrawal, useRequestWithdrawalApproval, useWithdrawalApprovalState, useWithdrawalCodeLookup,
  type PosMyRegister, type PosOutlet, type PosWithdrawalApprovalState, type PosWithdrawalCheck, type PosWithdrawalReceipt,
} from '../api/pos';
import { NumericKeypad } from '../components/NumericKeypad';
import { PosErrorAlert } from '../components/PosErrorAlert';
import { RegisterBanner } from '../components/RegisterBanner';
import { outcomeUnknown, type PosMessages } from '../errors';
import { WithdrawalReceiptDoc } from '../print/PosPrintDocs';
import { PrintButton, PrintHint } from '../print/PrintSheet';
import { paperForProfile } from '../print/printing';
import { RegisterGate } from './PosRegisterPage';

const CODE_LENGTH = 10;

/** Messages propres au retrait (le même code d'erreur n'a pas le même sens qu'au dépôt). */
const WITHDRAWAL_MESSAGES: PosMessages = {
  withdrawal_code_unusable: {
    title: 'Retrait plus valable',
    text: 'Ce retrait a été payé, a expiré ou a été annulé entre-temps : ne remettez rien. Lisez à nouveau le code avec le client.',
  },
  withdrawal_approval_required: {
    title: 'Validation de l’Admin PDV nécessaire',
    text: 'Ce retrait doit d’abord être validé par l’Admin du point de vente.',
  },
  withdrawal_payer_is_approver: {
    title: 'Paiement par un autre caissier',
    text: 'Vous avez validé ce retrait : un autre caissier doit le payer.',
  },
  customer_unavailable: {
    title: 'Retrait impossible au guichet',
    text: 'Ce retrait ne peut pas être payé au guichet. Le client doit se renseigner depuis son compte.',
  },
  id_number_mismatch: {
    title: 'Numéro de pièce différent',
    text: 'Le numéro saisi ne correspond pas à la pièce indiquée par le client. Ne payez pas. Vérifiez la pièce et ressaisissez le numéro.',
  },
  withdrawal_code_blocked: {
    title: 'Code bloqué',
    text: 'Numéro de pièce faux 3 fois : ce code est bloqué. Ne remettez rien. Le client doit annuler son retrait depuis son compte et en refaire un.',
  },
  identity_check_required: {
    title: 'Vérification obligatoire',
    text: '1re utilisation de cette pièce : vérifiez le nom et la date de naissance, puis cochez la case.',
  },
  id_document_locked: {
    title: 'Pièce déjà enregistrée avec un autre numéro',
    text: 'Le compte du client a déjà un autre numéro pour ce type de pièce. Ne payez pas. Le client doit contacter le support.',
  },
};

/** « 123 456 7890 », avec des points pour les chiffres pas encore saisis. */
function groupCode(digits: string): string {
  const padded = digits.padEnd(CODE_LENGTH, '·');
  return `${padded.slice(0, 3)} ${padded.slice(3, 6)} ${padded.slice(6)}`;
}

/** « 1990-01-31 » → « 31/01/1990 », sans passer par un fuseau horaire (une date de naissance n'a pas d'heure). */
function birthDate(value: string | null): string {
  const match = value?.match(/^(\d{4})-(\d{2})-(\d{2})$/);
  return match ? `${match[3]}/${match[2]}/${match[1]}` : 'Non renseignée';
}

/**
 * Retrait en point de vente (V2-H12, spec § 2.5) : le client dicte son code, le caissier voit ce qu'il doit vérifier sur
 * la pièce présentée (nom complet, date de naissance, type de pièce validé au KYC) et le montant fixé par la demande.
 * Paiement (V2-H12, 2e partie b) : numéro complet de la pièce (comparé par le serveur, V2-H13), confirmation, espèces remises et reçu. Le serveur
 * revérifie tout (code, expiration, validation de l'Admin, espèces) ; aucun débit du joueur, déjà fait à sa demande.
 */
export function PosWithdrawalPage() {
  return <RegisterGate>{(outlet, register) => <WithdrawalScreen outlet={outlet} register={register} />}</RegisterGate>;
}

function WithdrawalScreen({ outlet, register }: { outlet: PosOutlet; register: PosMyRegister }) {
  const session = useCurrentSession(outlet.id, register.id);
  const back = `/pos/outlets/${outlet.id}/registers/${register.id}`;

  if (session.isPending) return <div className="pos-state"><Spinner /></div>;

  const blockedReason = outlet.status !== 'active' || register.status !== 'active' || register.blocked.register
    ? null // le bandeau l'explique
    : !register.operations.includes('withdrawal') ? 'Vous n’avez pas la permission « Retrait » sur cette caisse.'
      : register.blocked.operations.includes('withdrawal') ? 'Le retrait est bloqué sur cette caisse par le Super Admin.' : null;

  return (
    <div className="stack">
      <h1 className="pos-title">Retrait <span className="muted">· caisse {register.code}</span></h1>
      <RegisterBanner outlet={outlet} register={register} />
      {blockedReason && <Alert tone="error" title="Opération non autorisée">{blockedReason}</Alert>}
      {!session.data && !session.isError && (
        <Alert tone="error" title="Caisse non ouverte">Ouvrez votre session de caisse avant toute opération. <Link to={back}>Ouvrir la session</Link></Alert>
      )}
      {session.data && canOperate(register, 'withdrawal') && outlet.status === 'active'
        ? <WithdrawalFlow outlet={outlet} register={register} back={back} />
        : <Link to={back} className="pos-back">Retour à la caisse</Link>}
    </div>
  );
}

type Step = 'code' | 'check' | 'confirm' | 'receipt';

/** Erreurs du paiement qui obligent à relire un code (payé, expiré ou annulé entre-temps, ou code refusé). */
const NEEDS_NEW_CODE = ['withdrawal_code_invalid', 'withdrawal_code_unusable', 'withdrawal_codes_locked', 'customer_unavailable',
  'withdrawal_code_blocked', 'id_document_locked'];

/** Erreurs du paiement qui renvoient à la vérification de la pièce (numéro à ressaisir ou case à cocher). */
const BACK_TO_CHECK = ['withdrawal_approval_required', 'id_number_mismatch', 'identity_check_required', 'validation_failed'];

/** Numéro tel que saisi : lettres, chiffres, espaces, tirets, points et barres (le serveur les retire). */
const cleanNumber = (value: string) => value.toUpperCase().replace(/[^0-9A-Z\s\-./]/g, '').slice(0, 40);

/** Même règle que le serveur (PosIdDocuments::normalize) : 4 à 30 lettres ou chiffres une fois les séparateurs retirés. */
function normalizeIdNumber(value: string): string | null {
  const plain = value.toUpperCase().replace(/[\s\-./]/g, '');
  return /^[A-Z0-9]{4,30}$/.test(plain) ? plain : null;
}

function WithdrawalFlow({ outlet, register, back }: { outlet: PosOutlet; register: PosMyRegister; back: string }) {
  const lookup = useWithdrawalCodeLookup(outlet.id, register.id);
  const pay = usePayWithdrawal(outlet.id, register.id);
  const [step, setStep] = useState<Step>('code');
  const [code, setCode] = useState('');
  const [check, setCheck] = useState<PosWithdrawalCheck | null>(null);
  const [idNumber, setIdNumber] = useState('');
  const [identityChecked, setIdentityChecked] = useState(false);
  const [approved, setApproved] = useState(false);
  const [receipt, setReceipt] = useState<PosWithdrawalReceipt | null>(null);
  const [codeError, setCodeError] = useState<unknown>(null);
  // Dernier envoi sans issue connue : seul « Réessayer » (même clé) est proposé.
  const [uncertain, setUncertain] = useState(false);
  const key = useRef<string>(newIdempotencyKey());
  const sending = useRef(false);

  function read() {
    if (lookup.isPending || code.length !== CODE_LENGTH) return;
    setCodeError(null);
    lookup.mutate(code, { onSuccess: (c) => { setCheck(c); setStep('check'); } });
  }

  function restart(error: unknown = null) {
    setStep('code'); setCode(''); setCheck(null); setIdNumber(''); setIdentityChecked(false); setApproved(false); setReceipt(null);
    setCodeError(error); setUncertain(false);
    lookup.reset(); pay.reset();
    key.current = newIdempotencyKey();
  }

  function confirmPayment() {
    if (!check || sending.current) return;
    sending.current = true;
    pay.mutate({ code, idNumber, identityChecked, idempotencyKey: key.current }, {
      onSuccess: (r) => { setUncertain(false); setReceipt(r); setStep('receipt'); },
      onError: (e) => {
        if (e instanceof ApiError && NEEDS_NEW_CODE.includes(e.code)) return restart(e);
        if (outcomeUnknown(e)) { setUncertain(true); return; }
        setUncertain(false);
        key.current = newIdempotencyKey();
        if (e instanceof ApiError && BACK_TO_CHECK.includes(e.code)) {
          if (e.code === 'id_number_mismatch') setIdNumber('');
          setStep('check');
        }
      },
      onSettled: () => { sending.current = false; },
    });
  }

  if (step === 'code' || !check) {
    return (
      <section className="pos-panel stack" aria-label="Code de retrait">
        <h2>Code de retrait du client</h2>
        <p className="muted">Le client a reçu ce code dans son compte en demandant son retrait. Le code seul ne suffit pas : il doit aussi présenter sa pièce d’identité.</p>
        <p className="pos-amount"><output aria-label="Code saisi">{groupCode(code)}</output></p>
        <NumericKeypad value={code} onChange={setCode} maxLength={CODE_LENGTH} label="Code de retrait" leadingZeros disabled={lookup.isPending} />
        <PosErrorAlert error={codeError ?? lookup.error} messages={WITHDRAWAL_MESSAGES} />
        <Button className="pos-big" block loading={lookup.isPending} disabled={code.length !== CODE_LENGTH} onClick={read}>Lire le code</Button>
        <Link to={back} className="pos-back">Retour à la caisse</Link>
      </section>
    );
  }

  const amount = formatMoney({ minor: check.amount_minor, currency: check.currency });
  const normalized = normalizeIdNumber(idNumber);
  const last4 = normalized?.slice(-4) ?? '';

  if (step === 'receipt' && receipt) {
    return (
      <section className="pos-panel stack" aria-label="Reçu du retrait">
        <Alert tone="success" title="Retrait payé">Remettez {amount} au client.</Alert>
        <dl className="pos-summary pos-receipt">
          <dt>Référence</dt><dd><code>{receipt.reference}</code></dd>
          <dt>Retrait</dt><dd><code>{receipt.withdrawal_reference}</code></dd>
          <dt>Date</dt><dd>{new Date(receipt.created_at).toLocaleString('fr-FR')}</dd>
          <dt>Point de vente</dt><dd>{receipt.outlet.name} ({receipt.outlet.code})</dd>
          <dt>Caisse</dt><dd>{receipt.register.code}</dd>
          <dt>Caissier</dt><dd>{receipt.cashier.name}</dd>
          <dt>Client</dt><dd>{receipt.customer.display_name} · {receipt.customer.phone_masked}</dd>
          <dt>Montant remis</dt><dd className="pos-strong">{formatMoney({ minor: receipt.amount_minor, currency: receipt.currency })}</dd>
        </dl>
        <PrintButton label="Imprimer le reçu" block format={paperForProfile(register.print_profile)}
          render={() => <WithdrawalReceiptDoc format={paperForProfile(register.print_profile)} receipt={receipt} />} />
        <PrintHint />
        <Button className="pos-big" block onClick={() => restart()}>Nouveau retrait</Button>
        <Link to={back} className="pos-back">Retour à la caisse</Link>
      </section>
    );
  }

  if (step === 'confirm') {
    return (
      <section className="pos-panel stack" aria-label="Confirmation du paiement">
        <h2>Remettez {amount} au client</h2>
        <dl className="pos-summary">
          <dt>Client</dt><dd className="pos-strong">{check.customer.full_name}</dd>
          <dt>Pièce vérifiée</dt><dd>{check.document.label} · fin <code>{last4}</code></dd>
          <dt>Montant</dt><dd className="pos-strong">{amount}</dd>
          <dt>Caisse</dt><dd>{register.code} · {outlet.name}</dd>
        </dl>
        <PosErrorAlert error={pay.error} messages={WITHDRAWAL_MESSAGES} />
        {uncertain && <p className="muted small">Le paiement est peut-être déjà enregistré. Réessayez : il ne sera pas compté deux fois, et le reçu s’affichera s’il est enregistré.</p>}
        <Button className="pos-big" block loading={pay.isPending} onClick={confirmPayment}>{uncertain ? 'Réessayer le paiement' : 'Confirmer le paiement'}</Button>
        <Button variant="ghost" block disabled={pay.isPending || uncertain} onClick={() => { pay.reset(); setStep('check'); }}>Retour</Button>
      </section>
    );
  }

  const expires = new Date(check.expires_at).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'short' });
  const firstUse = check.document.first_use;
  const canPay = normalized !== null && (!firstUse || identityChecked) && (!check.approval_required || approved);
  const remaining = pay.error instanceof ApiError && pay.error.code === 'id_number_mismatch'
    ? Number(pay.error.details.remaining_attempts ?? 0) : null;

  return (
    <section className="pos-panel stack" aria-label="Vérification du retrait">
      <h2>Vérifiez la pièce d’identité</h2>
      <p className="pos-customer">
        <span>Montant à remettre</span>
        <strong>{amount}</strong>
      </p>
      <dl className="pos-summary">
        <dt>Nom complet</dt><dd className="pos-strong">{check.customer.full_name}</dd>
        <dt>Date de naissance</dt><dd className="pos-strong">{birthDate(check.customer.birth_date)}</dd>
        <dt>Pièce à exiger</dt><dd className="pos-strong">{check.document.label}</dd>
        <dt>Référence</dt><dd><code>{check.reference}</code></dd>
        <dt>Code valable jusqu’au</dt><dd>{expires}</dd>
      </dl>
      <Alert tone="info" title="À vérifier avant de payer">
        <p>La pièce présentée doit être une « {check.document.label} », au même nom et à la même date de naissance, et la photo doit correspondre à la personne. Sinon, ne payez pas.</p>
      </Alert>
      {check.document.differs_from_kyc && (
        <p className="muted small">Pièce différente de celle de la vérification d’identité du compte : le client l’a choisie pour ce retrait.</p>
      )}
      {firstUse && (
        <Alert tone="warning" title="1re utilisation de cette pièce">
          <p>Son numéro sera enregistré sur le compte du client et ne pourra plus changer. Vérifiez avec soin le nom et la date de naissance.</p>
        </Alert>
      )}
      {check.approval_required && (
        <ApprovalPanel outletId={outlet.id} registerId={register.id} code={code} initial={check.approval} onApprovedChange={setApproved} />
      )}
      <TextField
        label="Numéro complet de la pièce"
        hint="Recopié depuis la pièce présentée. Le serveur le compare à celui donné par le client ; seuls les 4 derniers caractères sont gardés."
        name="id_number"
        autoComplete="off"
        autoCapitalize="characters"
        spellCheck={false}
        maxLength={40}
        value={idNumber}
        onChange={(e) => setIdNumber(cleanNumber(e.target.value))}
      />
      {firstUse && (
        <label className="pos-check" htmlFor="pos-identity-checked">
          <input id="pos-identity-checked" type="checkbox" checked={identityChecked} onChange={(e) => setIdentityChecked(e.target.checked)} />
          Nom et date de naissance vérifiés sur la pièce
        </label>
      )}
      <PosErrorAlert error={pay.error} messages={WITHDRAWAL_MESSAGES} />
      {remaining !== null && remaining > 0 && (
        <p className="muted small">Encore {remaining} essai{remaining > 1 ? 's' : ''} ; ensuite le code sera bloqué.</p>
      )}
      <Button className="pos-big" block disabled={!canPay}
        onClick={() => { key.current = newIdempotencyKey(); pay.reset(); setUncertain(false); setStep('confirm'); }}>Payer le retrait</Button>
      <Button variant="secondary" className="pos-big" block onClick={() => restart()}>Lire un autre code</Button>
      <Link to={back} className="pos-back">Retour à la caisse</Link>
    </section>
  );
}

const clock = (iso: string) => new Date(iso).toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });

/**
 * Validation de l'Admin du PDV (V2-H12, spec § 2.4) : le caissier demande, puis l'écran suit la décision tout seul
 * (toutes les 15 s tant qu'elle attend). Le serveur décide de tout ; le paiement revérifiera la validation.
 */
function ApprovalPanel({ outletId, registerId, code, initial, onApprovedChange }: {
  outletId: string; registerId: string; code: string; initial: PosWithdrawalApprovalState | null;
  /** Validée et toujours valable : le bouton « Payer » s'active (le serveur revérifie au paiement). */
  onApprovedChange: (approved: boolean) => void;
}) {
  const request = useRequestWithdrawalApproval(outletId, registerId);
  const [approvalId, setApprovalId] = useState<string | null>(initial?.id ?? null);
  const state = useWithdrawalApprovalState(outletId, registerId, approvalId);
  // Une clé par intention : gardée après une coupure réseau, renouvelée après une réponse du serveur.
  const key = useRef(newIdempotencyKey());
  const current = state.data ?? (request.data?.id === approvalId ? request.data : null) ?? (initial?.id === approvalId ? initial : null);
  // Payé, expiré ou annulé depuis la demande : rien à attendre ni à redemander.
  const expired = current?.still_valid === false;
  const approved = !expired && current?.status === 'approved';
  useEffect(() => { onApprovedChange(approved); }, [approved, onApprovedChange]);

  function ask() {
    if (request.isPending) return;
    request.mutate({ code, idempotencyKey: key.current }, {
      onSuccess: (approval) => { key.current = newIdempotencyKey(); setApprovalId(approval.id); },
    });
  }

  const askButton = (label: string) => (
    <Button className="pos-big" block loading={request.isPending} onClick={ask}>{label}</Button>
  );

  return (
    <div className="stack" aria-live="polite">
      {!current && (
        <Alert tone="warning" title="Validation de l’Admin PDV nécessaire">
          <p>Ce montant dépasse le seuil fixé par le Super Admin : demandez la validation à l’Admin du point de vente avant de payer.</p>
        </Alert>
      )}
      {expired && (
        <Alert tone="warning" title="Ce retrait n’est plus valable">
          <p>Il a été payé, a expiré ou a été annulé depuis la demande : ne le payez pas. Lisez un autre code.</p>
        </Alert>
      )}
      {!expired && current?.status === 'pending' && (
        <Alert tone="info" title="En attente de l’Admin du point de vente">
          <p>Demande envoyée à {clock(current.requested_at)}. La réponse s’affichera ici toute seule.</p>
        </Alert>
      )}
      {!expired && current?.status === 'approved' && (
        <Alert tone="success" title={`Validé par ${current.decided_by ?? 'l’Admin'} à ${clock(current.decided_at!)}`}>
          {current.reason && <p>Motif : {current.reason}</p>}
        </Alert>
      )}
      {!expired && current?.status === 'refused' && (
        <Alert tone="error" title={`Refusé par ${current.decided_by ?? 'l’Admin'}`}>
          <p>Motif : {current.reason}</p>
        </Alert>
      )}
      <PosErrorAlert error={request.error} messages={WITHDRAWAL_MESSAGES} />
      {!current && askButton('Demander la validation')}
      {!expired && current?.status === 'refused' && askButton('Redemander la validation')}
    </div>
  );
}
