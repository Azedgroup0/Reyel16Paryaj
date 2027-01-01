import { useState, type FormEvent } from 'react';
import { Link } from 'react-router-dom';
import { ApiError, type Money } from '../../../shared/api/client';
import { Alert } from '../../../shared/components/Alert';
import { Button } from '../../../shared/components/Button';
import { ErrorAlert } from '../../../shared/components/ErrorAlert';
import { Icon } from '../../../shared/components/Icon';
import { MoneyText } from '../../../shared/components/MoneyText';
import { SelectField } from '../../../shared/components/SelectField';
import { TextField } from '../../../shared/components/TextField';
import { formatMoney } from '../../../shared/format/money';
import { parseStakeMinor, sanitizeStake } from '../../betting/slip/stake';
import { useKyc } from '../../kyc/api/kyc';
import {
  CASH_ID_LABELS, CASH_ID_TYPES, formatDateTime, maskedIdDocument, normalizeIdNumber, useCashIdDocuments, useRequestCashWithdrawal,
  type CashIdType, type CashOutlet, type CashWithdrawalResult,
} from '../api/pointOfSale';
import type { Withdrawal } from '../api/withdrawals';
import { KycRequiredAlert } from './KycRequiredAlert';

/** Étape KYC du retrait cash : rien si l'identité est validée ou pas exigée ; sinon ce que le joueur doit faire. */
function KycStep({ status, reason }: { status: 'none' | 'pending' | 'rejected'; reason: string | null }) {
  if (status === 'pending') {
    return (
      <Alert tone="info" title="Vérification en cours">
        Vous pourrez retirer dès que votre identité est validée. <Link to="/verification">Voir mon dossier</Link>
      </Alert>
    );
  }
  if (status === 'rejected') {
    return (
      <Alert tone="warning" title="Identité refusée">
        {reason ? <>Motif : {reason}. </> : null}Envoyez une nouvelle pièce d'identité et un selfie pour pouvoir retirer.{' '}
        <Link to="/verification">Renvoyer mes documents</Link>
      </Alert>
    );
  }
  return (
    <Alert tone="warning" title="Vérification d'identité requise">
      Un retrait en point de vente exige une identité vérifiée. La pièce que vous enverrez sera celle à présenter au guichet.{' '}
      <Link to="/verification">Vérifier mon identité</Link>
    </Alert>
  );
}

/** Code reçu : affiché ici une fois, puis dans « Mes derniers retraits » tant que le retrait attend. */
function CashCode({ result, onDone }: { result: CashWithdrawalResult; onDone: () => void }) {
  return (
    <div className="stack-sm">
      <Alert tone="success" title="Retrait demandé">
        <MoneyText value={result.withdrawal.amount} /> sont réservés sur votre solde. Présentez ce code et votre pièce au
        guichet de <strong>{result.outlet.name}</strong>{result.outlet.address ? <> ({result.outlet.address})</> : null}.
      </Alert>
      <p className="cash-code" aria-label="Code de retrait"><strong className="mono">{result.code}</strong></p>
      <ul className="cash-details small">
        <li>Pièce à présenter : {maskedIdDocument(result.id_document.type, result.id_document.last4)}</li>
        <li>À retirer avant le {formatDateTime(result.expires_at)}</li>
      </ul>
      <p className="money-note">
        <Icon name="lock" size={15} />
        <span>Ne donnez ce code à personne d'autre que le caissier. Il reste visible dans « Mes derniers retraits » tant que le retrait attend.</span>
      </p>
      <Button block variant="secondary" onClick={onDone}>Terminé</Button>
    </div>
  );
}

/** Message d'un refus du serveur (le serveur reste la seule protection ; l'écran explique). */
function CashError({ error, currency }: { error: ApiError; currency: string }) {
  switch (error.code) {
    case 'kyc_required':
      return <KycRequiredAlert error={error} operation="withdrawal" currency={currency} />;
    case 'id_document_locked': {
      const last4 = typeof error.details.last4 === 'string' ? error.details.last4 : null;
      return (
        <Alert tone="error" title="Numéro de pièce différent">
          Un autre numéro est déjà enregistré pour cette pièce{last4 ? <> (••••{last4})</> : null}. Utilisez ce numéro, ou
          contactez le support pour le changer.
        </Alert>
      );
    }
    case 'withdrawal_already_pending':
      return <Alert tone="info" title="Retrait déjà en cours">Vous avez déjà un retrait en cours : attendez qu'il soit terminé, ou annulez-le dans « Mes derniers retraits ».</Alert>;
    case 'outlet_not_active':
      return <Alert tone="error" title="Point de vente fermé">Ce point de vente n'est plus ouvert. Choisissez-en un autre.</Alert>;
    case 'insufficient_funds':
      return <Alert tone="error" title="Solde insuffisant">Ce montant dépasse votre solde disponible.</Alert>;
    case 'withdrawal_daily_limit_exceeded':
      return (
        <Alert tone="error" title="Plafond de retraits atteint">
          Vous avez atteint le plafond de retraits sur 24 heures.
          {typeof error.details.remaining_minor === 'number' && <> Vous pouvez encore retirer {formatMoney({ minor: error.details.remaining_minor, currency })}.</>}
        </Alert>
      );
    case 'validation_failed':
      return null; // affiché sous chaque champ
    default:
      if (error.status === 0) {
        return (
          <Alert tone="warning" title="Réponse non reçue">
            La connexion a été coupée. Ouvrez « Mes derniers retraits » : si un retrait en point de vente y apparaît, son
            code y est affiché. Sinon, réessayez.
          </Alert>
        );
      }
      return <ErrorAlert error={error} />;
  }
}

/**
 * Retrait en espèces dans un point de vente (V2-H13) : identité vérifiée, PDV, montant, pièce, puis code à présenter au
 * guichet. Une pièce déjà utilisée pour un retrait cash payé garde son numéro : le joueur le retape (le serveur le
 * compare), il ne peut pas en donner un autre. Le code n'est jamais gardé par l'écran (ni stockage, ni journal).
 */
export function CashWithdrawal({ outlets, currency, balance, min, max, pending }: {
  outlets: CashOutlet[];
  currency: string;
  balance?: Money;
  min?: Money;
  max?: Money;
  pending?: Withdrawal;
}) {
  const kyc = useKyc();
  const kycBlocks = !!kyc.data && kyc.data.required_for_withdrawal && kyc.data.status !== 'approved';
  const documents = useCashIdDocuments(!!kyc.data && !kycBlocks);
  const request = useRequestCashWithdrawal();
  const [outletId, setOutletId] = useState(outlets.length === 1 ? outlets[0]!.id : '');
  const [amount, setAmount] = useState('');
  const [chosenType, setChosenType] = useState<CashIdType | null>(null);
  const [idNumber, setIdNumber] = useState('');
  const [result, setResult] = useState<CashWithdrawalResult | null>(null);

  if (kyc.isPending) return <p className="muted small" role="status">Chargement…</p>;
  if (kyc.error) return <ErrorAlert error={kyc.error} onRetry={() => kyc.refetch()} />;
  if (kycBlocks) {
    const status = kyc.data.status as 'none' | 'pending' | 'rejected';
    return <KycStep status={status} reason={kyc.data.latest_submission?.rejection_reason ?? null} />;
  }
  if (result) return <CashCode result={result} onDone={() => { setResult(null); request.reset(); }} />;
  if (outlets.length === 0) {
    return <Alert tone="info" title="Aucun point de vente ouvert">Aucun point de vente n'accepte de retrait pour le moment. Réessayez plus tard.</Alert>;
  }
  if (documents.isPending) return <p className="muted small" role="status">Chargement…</p>;
  if (documents.error) return <ErrorAlert error={documents.error} onRetry={() => documents.refetch()} />;

  const idType: CashIdType = chosenType ?? documents.data.kyc_document_type ?? 'passport';
  const locked = documents.data.locked.find((d) => d.id_type === idType) ?? null;
  const normalized = normalizeIdNumber(idNumber);
  const lockedMismatch = locked !== null && normalized !== null && !normalized.endsWith(locked.last4);
  const amountMinor = parseStakeMinor(amount);
  const outOfBounds = amountMinor !== null && !!min && !!max && (amountMinor < BigInt(min.minor) || amountMinor > BigInt(max.minor));
  const aboveBalance = amountMinor !== null && !!balance && amountMinor > BigInt(balance.minor);
  const error = request.error instanceof ApiError ? request.error : null;
  const ready = outletId !== '' && amountMinor !== null && amountMinor > 0n && !outOfBounds && !aboveBalance
    && normalized !== null && !lockedMismatch && !pending;

  function submit(e: FormEvent) {
    e.preventDefault();
    if (!ready || amountMinor === null || normalized === null) return;
    request.mutate(
      { outletId, amountMinor: Number(amountMinor), idType, idNumber: normalized },
      { onSuccess: (data) => { setResult(data); setAmount(''); setIdNumber(''); } },
    );
  }

  return (
    <form className="deposit-form stack-sm" onSubmit={submit} noValidate>
      {pending && (
        <Alert tone="info" title="Retrait en cours">
          Votre retrait de <MoneyText value={pending.amount} /> est en cours. Vous pourrez en demander un autre une fois celui-ci terminé.
        </Alert>
      )}
      {error && <CashError error={error} currency={currency} />}

      <SelectField
        label="Point de vente"
        name="cash-outlet"
        value={outletId}
        onChange={(e) => setOutletId(e.target.value)}
        options={[
          ...(outlets.length > 1 ? [{ value: '', label: 'Choisissez un point de vente' }] : []),
          ...outlets.map((o) => ({ value: o.id, label: o.address ? `${o.name} — ${o.address}` : o.name })),
        ]}
        error={error?.fieldErrors.outlet_id}
      />
      <TextField
        className="amount-field"
        label="Montant du retrait"
        inputMode="decimal"
        name="cash-amount"
        autoComplete="off"
        prefix={currency}
        placeholder="0.00"
        value={amount}
        onChange={(e) => setAmount(sanitizeStake(e.target.value))}
        hint={min && max ? `De ${formatMoney(min)} à ${formatMoney(max)}` : undefined}
        error={error?.fieldErrors.amount_minor
          ?? (aboveBalance ? 'Ce montant dépasse votre solde disponible.' : undefined)
          ?? (outOfBounds && min && max ? `Le montant doit être compris entre ${formatMoney(min)} et ${formatMoney(max)}.` : undefined)}
      />
      <SelectField
        label="Pièce à présenter au guichet"
        name="cash-id-type"
        value={idType}
        onChange={(e) => { setChosenType(e.target.value as CashIdType); setIdNumber(''); }}
        options={CASH_ID_TYPES.map((t) => ({ value: t.value, label: t.label }))}
        error={error?.fieldErrors.id_type}
      />
      <TextField
        label={`Numéro : ${CASH_ID_LABELS[idType]}`}
        name="cash-id-number"
        autoComplete="off"
        autoCapitalize="characters"
        spellCheck={false}
        value={idNumber}
        onChange={(e) => setIdNumber(e.target.value)}
        hint={locked
          ? `Numéro enregistré : ${maskedIdDocument(idType, locked.last4)}. Retapez ce numéro ; il ne peut pas être changé ici.`
          : 'Le caissier vérifiera ce numéro sur votre pièce.'}
        error={error?.fieldErrors.id_number
          ?? (lockedMismatch && locked ? `Ce n'est pas le numéro enregistré (${maskedIdDocument(idType, locked.last4)}).` : undefined)
          ?? (idNumber !== '' && normalized === null ? 'De 4 à 30 lettres ou chiffres.' : undefined)}
      />

      <Button type="submit" block className="money-submit" loading={request.isPending} disabled={!ready}>
        Obtenir mon code de retrait
      </Button>
      <p className="money-note">
        <Icon name="lock" size={15} />
        <span>Le montant est réservé tout de suite sur votre solde. Vous le recevez en espèces au guichet, avec le code et votre pièce.</span>
      </p>
    </form>
  );
}
