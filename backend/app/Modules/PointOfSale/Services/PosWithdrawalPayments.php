<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Services\PayoutService;
use App\Modules\PointOfSale\Enums\CashMovementType;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosWithdrawalApproval;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Support\Http\ApiException;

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
 * Aucun débit du portefeuille : le montant a été réservé à la demande du joueur. Le numéro complet de la pièce n'est
 * jamais demandé ni gardé.
 */
class PosWithdrawalPayments
{
    public function __construct(
        private readonly PosWithdrawalCodes $codes,
        private readonly PosWithdrawalApprovals $approvals,
        private readonly PosOperationGate $gate,
        private readonly PosCash $cash,
        private readonly PayoutService $payouts,
    ) {}

    /**
     * @param  string  $idLast4  4 derniers caractères du numéro de la pièce présentée (chiffres ou lettres)
     * @return array{operation: PosCounterOperation, transaction: PaymentTransaction, customer: User}
     *
     * @throws ApiException conditions du § 5.1 | refus de la lecture du code | withdrawal_code_unusable
     *                      | withdrawal_approval_required | withdrawal_payer_is_approver | insufficient_cash
     *                      | idempotency_key_reused
     */
    public function pay(User $cashier, PosRegister $register, string $code, string $idLast4, string $idempotencyKey): array
    {
        $read = $this->codes->lookup($cashier, $register, $code);
        /** @var PosWithdrawalCode $withdrawalCode */
        $withdrawalCode = $read['code'];
        $transaction = $read['transaction'];
        $idLast4 = strtoupper($idLast4);

        $operation = $this->gate->run($cashier, $register, PosOperation::Withdrawal, (int) $transaction->amount_minor,
            $transaction->currency, $idempotencyKey, ['withdrawal_code' => $withdrawalCode->id, 'id_last4' => $idLast4],
            function (PosOperationContext $context) use ($withdrawalCode, $idLast4) {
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

                $this->cash->record($context->session, CashMovementType::Withdrawal, $context->amountMinor, $context->actor, $context->reference);
                $this->payouts->markPaidAtCounter($transaction, [
                    'outlet_id' => $context->outlet->id,
                    'register_id' => $context->register->id,
                    'counter_operation_reference' => $context->reference,
                ]);

                return ['withdrawal_reference' => $transaction->reference, 'customer_id' => $transaction->user_id,
                    'id_last4' => $idLast4, 'approval_id' => $approval?->id];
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

        return ['operation' => $operation, 'transaction' => $transaction->fresh(), 'customer' => $read['customer']];
    }
}
