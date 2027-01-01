<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Notifications\Services\PlayerNotifier;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Services\PayoutService;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Http\Resources\PosWithdrawalCodeResource;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosPlayerIdDocument;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosWithdrawalApproval;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Support\Http\ApiException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Paiement d'un retrait en point de vente au guichet (V2-H12, 2e partie b, spec § 2.5, étapes 6 et 7).
 *
 * 1. Lecture du code (PosWithdrawalCodes::lookup) : mêmes conditions que l'écran Retrait, interrupteur des retraits,
 *    anti-essais (un code faux compte ici aussi), client toujours éligible.
 * 2. Par PosOperationGate (sept conditions du § 5.1, idempotence, refus tracés), dans une seule transaction :
 *    - code et retrait relus sous verrou : ni payé, ni expiré, ni annulé (course avec l'expiration ou l'annulation) ;
 *    - au-delà du seuil, validation de l'Admin PDV toujours valable, et jamais payée par l'Admin qui l'a donnée ;
 *    - espèces − dans la caisse (insufficient_cash) ;
 *    - retrait « payé » dans Payments (PayoutService::markPaidAtCounter : audit, joueur prévenu) ;
 *    - code marqué payé avec la caisse, le caissier, l'opération et les 4 derniers caractères de la pièce.
 * Aucun débit du portefeuille : le montant a été réservé à la demande du joueur.
 *
 * Retrait cash (V2-H13, décidé le 23/12) : le caissier saisit le numéro complet de la pièce présentée ; il doit être
 * celui donné par le joueur à la demande (comparaison des empreintes, jamais du numéro en clair). Numéro faux : refusé,
 * tracé (4 derniers caractères), et au 3e le code est bloqué. 1re utilisation d'un type de pièce : la case « Nom et date
 * de naissance vérifiés » est obligatoire ; au paiement, le numéro est verrouillé pour ce type et le joueur prévenu.
 */
class PosWithdrawalPayments
{
    public function __construct(
        private readonly PosWithdrawalCodes $codes,
        private readonly PosWithdrawalApprovals $approvals,
        private readonly PosOperationGate $gate,
        private readonly PosCash $cash,
        private readonly PayoutService $payouts,
        private readonly PosAudit $audit,
        private readonly PlayerNotifier $notifier,
    ) {}

    /**
     * @param  string  $idNumber  numéro complet de la pièce présentée, tel que saisi
     * @return array{operation: PosCounterOperation, transaction: PaymentTransaction, customer: User}
     *
     * @throws ApiException conditions du § 5.1 | refus de la lecture du code | id_number_mismatch | withdrawal_code_blocked
     *                      | identity_check_required | id_document_locked | withdrawal_code_unusable
     *                      | withdrawal_approval_required | withdrawal_payer_is_approver | insufficient_cash
     *                      | idempotency_key_reused
     * @throws ValidationException numéro de pièce mal formé
     */
    public function pay(User $cashier, PosRegister $register, string $code, string $idNumber, bool $identityChecked, string $idempotencyKey): array
    {
        $read = $this->codes->lookup($cashier, $register, $code);
        /** @var PosWithdrawalCode $withdrawalCode */
        $withdrawalCode = $read['code'];
        $transaction = $read['transaction'];

        $normalized = PosIdDocuments::normalize($idNumber)
            ?? throw ValidationException::withMessages(['id_number' => __('Numéro de pièce invalide : 4 à 30 lettres ou chiffres.')]);
        $idLast4 = PosIdDocuments::last4($normalized);
        $document = $this->checkDocument($cashier, $register, $withdrawalCode, $normalized, $identityChecked);

        $operation = $this->gate->run($cashier, $register, PosOperation::Withdrawal, (int) $transaction->amount_minor,
            $transaction->currency, $idempotencyKey, ['withdrawal_code' => $withdrawalCode->id, 'id_last4' => $idLast4],
            function (PosOperationContext $context) use ($withdrawalCode, $idLast4, $document) {
                if (! config('payments.withdrawals.enabled')) {
                    throw new ApiException('withdrawals_suspended', __('Retraits suspendus.'), 409);
                }

                // Sous verrou : un paiement simultané sur une autre caisse, l'expiration ou l'annulation par le joueur
                // passent avant ou après, jamais en même temps.
                $locked = PosWithdrawalCode::whereKey($withdrawalCode->id)->lockForUpdate()->firstOrFail();
                $transaction = PaymentTransaction::whereKey($locked->payment_transaction_id)->lockForUpdate()->firstOrFail();
                $locked->setRelation('transaction', $transaction);
                if (! PosWithdrawalCodes::usable($locked, $context->outlet)) {
                    throw new ApiException('withdrawal_code_unusable', __('Ce retrait n\'est plus valable (payé, expiré ou annulé).'), 409);
                }

                $approval = null;
                if ($this->codes->approvalRequired((int) $transaction->amount_minor)) {
                    $approval = $this->approvals->latest($locked);
                    if ($approval?->status !== PosWithdrawalApproval::APPROVED) {
                        throw new ApiException('withdrawal_approval_required', __('Ce retrait doit d\'abord être validé par l\'Admin du point de vente.'), 409);
                    }
                    // Décidé le 15/12 : celui qui valide ne paie pas, sinon une seule personne ferait les deux contrôles.
                    if ((int) $approval->decided_by === (int) $context->actor->id) {
                        throw new ApiException('withdrawal_payer_is_approver', __('Vous avez validé ce retrait : un autre caissier doit le payer.'), 403);
                    }
                }

                // 1re utilisation de ce type : le numéro est verrouillé pour le joueur (au plus un par type).
                if ($document !== null) {
                    $this->lockDocument($transaction, $document);
                }

                $this->cash->record($context->session, CashMovementType::Withdrawal, $context->amountMinor, $context->actor, $context->reference);
                $this->payouts->markPaidAtCounter($transaction, [
                    'outlet_id' => $context->outlet->id,
                    'register_id' => $context->register->id,
                    'counter_operation_reference' => $context->reference,
                ]);

                return ['withdrawal_reference' => $transaction->reference, 'customer_id' => $transaction->user_id,
                    'id_last4' => $idLast4, 'approval_id' => $approval?->id,
                    'id_type' => $locked->id_type?->value, 'id_first_use' => $document !== null];
            },
            recorded: function (PosCounterOperation $operation, PosOperationContext $context) use ($withdrawalCode, $idLast4) {
                PosWithdrawalCode::whereKey($withdrawalCode->id)->firstOrFail()->forceFill([
                    'paid_at' => now(),
                    'paid_register_id' => $context->register->id,
                    'paid_by' => $context->actor->id,
                    'counter_operation_id' => $operation->id,
                    'id_last4' => $idLast4,
                ])->save();
            });

        if ($document !== null && ! $operation->replayed) {
            $label = PosWithdrawalCodeResource::DOCUMENT_LABELS[$document['type']] ?? $document['type'];
            $this->notifier->idDocumentFirstUsed($read['customer'], mb_strtolower(mb_substr($label, 0, 1)).mb_substr($label, 1), $transaction->reference);
        }

        return ['operation' => $operation, 'transaction' => $transaction->fresh(), 'customer' => $read['customer']];
    }

    /**
     * Numéro saisi au guichet comparé à celui donné par le joueur. Faux : compté sur le code et tracé dans le journal du
     * PDV (4 derniers caractères), hors de la transaction du paiement pour qu'il reste écrit ; au 3e, code bloqué.
     *
     * Un numéro déjà verrouillé pour ce type (paiement d'une autre demande entre-temps) doit être le même.
     *
     * @return array{type: string, hash: string, last4: string}|null numéro à verrouiller (1re utilisation du type), sinon null
     */
    private function checkDocument(User $cashier, PosRegister $register, PosWithdrawalCode $code, string $normalized, bool $identityChecked): ?array
    {
        // Code créé avant le retrait cash (sans numéro donné par le joueur) : rien à comparer ni à verrouiller.
        if ($code->id_number_hash === null || $code->id_type === null) {
            return null;
        }

        $key = PosWithdrawalCodes::key() ?? throw PosWithdrawalCodes::unavailable();
        $hash = PosIdDocuments::hash($normalized, $key);

        if (! hash_equals($code->id_number_hash, $hash)) {
            $failures = DB::transaction(function () use ($cashier, $register, $code, $normalized) {
                $locked = PosWithdrawalCode::whereKey($code->id)->lockForUpdate()->firstOrFail();
                $failures = (int) $locked->id_failures + 1;
                PosWithdrawalCode::whereKey($code->id)->update(['id_failures' => $failures]);
                $this->audit->record(AuditAction::PosWithdrawalIdRefused, PosOutlet::findOrFail($register->outlet_id), $register,
                    actor: $cashier, result: 'refused',
                    metadata: ['typed_last4' => PosIdDocuments::last4($normalized), 'failures' => $failures, 'max' => PosWithdrawalCode::MAX_ID_FAILURES],
                    reference: $code->transaction?->reference);

                return $failures;
            });

            if ($failures >= PosWithdrawalCode::MAX_ID_FAILURES) {
                throw new ApiException('withdrawal_code_blocked',
                    __('Numéro de pièce faux 3 fois : ce code est bloqué. Le client doit annuler son retrait depuis son compte et en refaire un.'), 409);
            }

            throw new ApiException('id_number_mismatch',
                __('Le numéro ne correspond pas à la pièce indiquée par le client. Ne payez pas.'), 422,
                ['remaining_attempts' => PosWithdrawalCode::MAX_ID_FAILURES - $failures]);
        }

        $locked = PosPlayerIdDocument::where('user_id', $code->transaction?->user_id)->where('id_type', $code->id_type->value)->first();
        if ($locked !== null) {
            if (! hash_equals($locked->id_number_hash, $hash)) {
                throw new ApiException('id_document_locked',
                    __('Un autre numéro est déjà enregistré pour cette pièce sur le compte du client. Ne payez pas.'), 409);
            }

            return null;
        }
        if (! $identityChecked) {
            throw new ApiException('identity_check_required',
                __('1re utilisation de cette pièce : vérifiez le nom et la date de naissance, puis cochez la case.'), 422);
        }

        return ['type' => $code->id_type->value, 'hash' => $hash, 'last4' => PosIdDocuments::last4($normalized)];
    }

    /**
     * Verrouille le numéro pour ce type (dans la transaction du paiement). Un autre numéro déjà verrouillé entre la
     * demande et le paiement (autre retrait payé ailleurs) : refusé.
     *
     * @param  array{type: string, hash: string, last4: string}  $document
     */
    private function lockDocument(PaymentTransaction $transaction, array $document): void
    {
        $existing = PosPlayerIdDocument::where('user_id', $transaction->user_id)->where('id_type', $document['type'])->lockForUpdate()->first();
        if ($existing === null) {
            try {
                DB::transaction(fn () => PosPlayerIdDocument::create([
                    'user_id' => $transaction->user_id,
                    'id_type' => $document['type'],
                    'id_number_hash' => $document['hash'],
                    'id_number_last4' => $document['last4'],
                    'locked_by_transaction_id' => $transaction->id,
                    'locked_at' => now(),
                ]));

                return;
            } catch (UniqueConstraintViolationException) {
                $existing = PosPlayerIdDocument::where('user_id', $transaction->user_id)->where('id_type', $document['type'])->firstOrFail();
            }
        }

        if (! hash_equals($existing->id_number_hash, $document['hash'])) {
            throw new ApiException('id_document_locked',
                __('Un autre numéro est déjà enregistré pour cette pièce sur le compte du client. Ne payez pas.'), 409);
        }
    }
}
