<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\Payments\Services\PayoutService;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Support\Http\ApiException;
use App\Support\Money;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Demande de retrait en point de vente par le joueur (V2-H12, 1re partie, décidée le 15/12) : le joueur choisit un PDV
 * ouvert et un montant ; le montant est réservé par le circuit de retrait de Payments (PayoutService::reserve, mêmes
 * règles que MonCash et NatCash : KYC, un seul retrait en cours, plafond sur 24 heures), puis un code est créé pour ce
 * PDV (PosWithdrawalCodes::issue). Le tout dans une seule transaction : sans code, rien n'est réservé.
 *
 * Retrait cash (V2-H13, décidé le 23/12) : le joueur choisit aussi la pièce avec laquelle il retirera l'argent
 * (passeport, permis de conduire ou CIN) et en donne le numéro ; un numéro différent de celui verrouillé pour ce type
 * est refusé (PosIdDocuments). Le code reste visible pour lui seul dans « Mes retraits » tant que le retrait attend.
 *
 * Ne dépend que de l'interrupteur des retraits (PAYMENTS_WITHDRAWALS_ENABLED) et du module PDV, jamais de Plop Plop :
 * un retrait « pos » n'est jamais envoyé à un prestataire (payments:payouts ne lit que son prestataire).
 * Code non utilisé avant son expiration : retrait libéré et montant rendu (pos:expire-withdrawal-codes).
 */
class PosPlayerWithdrawals
{
    public function __construct(
        private readonly PayoutService $payouts,
        private readonly PosWithdrawalCodes $codes,
        private readonly PosIdDocuments $documents,
    ) {}

    /**
     * @param  string  $idNumber  numéro déjà normalisé (PosIdDocuments::normalize)
     * @return array{transaction: PaymentTransaction, code: string, expires_at: Carbon, outlet: PosOutlet}
     *
     * @throws ApiException payment_provider_unavailable | not_a_player | outlet_not_active | withdrawal_codes_unavailable
     *                      | id_document_locked | kyc_required | withdrawal_already_pending
     *                      | withdrawal_daily_limit_exceeded | insufficient_funds | wallet_frozen | currency_not_supported
     */
    public function request(User $user, PosOutlet $outlet, Money $amount, KycDocumentType $idType, string $idNumber): array
    {
        if (! config('payments.withdrawals.enabled')) {
            throw new ApiException('payment_provider_unavailable', __('Les retraits ne sont pas disponibles pour le moment.'), 422);
        }
        // Un compte de PDV n'est jamais un joueur (D-22, A2) : en plus d'EnsurePosAccountScope, qui ne voit que la session.
        if ($user->isPosAccount()) {
            throw new ApiException('not_a_player', __('Seul un joueur peut retirer.'), 422);
        }
        if ($outlet->status !== OutletStatus::Active) {
            throw new ApiException('outlet_not_active', __('Ce point de vente n\'est pas ouvert.'), 409);
        }
        if (! in_array($idType, PosIdDocuments::TYPES, true)) {
            throw new ApiException('id_type_not_accepted', __('Cette pièce n\'est pas acceptée pour un retrait au guichet.'), 422);
        }
        // Normalisé ici aussi (le contrôleur le fait déjà) : l'empreinte comparée au guichet ne dépend jamais des espaces.
        $idNumber = PosIdDocuments::normalize($idNumber)
            ?? throw new ApiException('id_number_invalid', __('Numéro de pièce invalide : 4 à 30 lettres ou chiffres.'), 422);
        $key = PosWithdrawalCodes::key() ?? throw PosWithdrawalCodes::unavailable();
        $idDocument = ['type' => $idType, 'hash' => PosIdDocuments::hash($idNumber, $key), 'last4' => PosIdDocuments::last4($idNumber)];

        // Une seule transaction : une erreur à la création du code (clé absente, PDV fermé entre-temps) annule aussi la
        // réservation du montant et son audit.
        return DB::transaction(function () use ($user, $outlet, $amount, $idDocument) {
            $this->documents->assertAllowed($user, $idDocument['type'], $idDocument['hash']);

            $transaction = $this->payouts->reserve(
                $user,
                PosWithdrawalCodes::PROVIDER,
                $amount,
                PayoutService::COUNTER_METHOD,
                PayoutService::methodLabel(PayoutService::COUNTER_METHOD),
                ['outlet_id' => $outlet->id],
            );

            $code = $this->codes->issue($transaction, $outlet, $idDocument);
            $issued = PosWithdrawalCode::where('payment_transaction_id', $transaction->id)->firstOrFail();

            return ['transaction' => $transaction, 'code' => $code, 'expires_at' => $issued->expires_at, 'outlet' => $outlet];
        });
    }

    /**
     * Ce que le joueur voit de son retrait cash dans « Mes retraits » : PDV, expiration, pièce choisie (numéro masqué),
     * et le code, seulement pour lui et tant que le retrait attend (jamais pour un autre utilisateur).
     *
     * @return array{outlet: array{id: string, name: string, address: string|null}|null, expires_at: string|null, id_document: array{type: string, last4: string}|null, code: string|null, blocked: bool}|null
     */
    public static function details(PaymentTransaction $transaction, ?User $viewer): ?array
    {
        $code = PosWithdrawalCode::with('outlet')->where('payment_transaction_id', $transaction->id)->first();
        if ($code === null) {
            return null;
        }

        $owner = $viewer !== null && (int) $viewer->id === (int) $transaction->user_id;
        $plain = null;
        if ($owner && $transaction->status === PaymentStatus::Pending && ! $code->isPaid() && ! $code->isExpired() && ! $code->isBlocked()
            && $code->getRawOriginal('code_encrypted') !== null) {
            try {
                $plain = $code->code_encrypted;
            } catch (DecryptException) {
                // Clé de l'application changée : le code n'est plus lisible ici, mais reste payable (empreinte).
                $plain = null;
            }
        }

        return [
            'outlet' => $code->outlet === null ? null
                : ['id' => (string) $code->outlet->id, 'name' => $code->outlet->name, 'address' => $code->outlet->address],
            'expires_at' => $code->expires_at->toIso8601String(),
            'id_document' => $code->id_type === null ? null : ['type' => $code->id_type->value, 'last4' => $code->id_number_last4],
            'code' => $plain === null ? null : PosWithdrawalCodes::format($plain),
            // 3 numéros de pièce faux au guichet : le joueur annule et refait une demande (V2-H13).
            'blocked' => $code->isBlocked() && $code->paid_at === null,
        ];
    }

    /**
     * Libère les retraits au guichet dont le code a expiré sans être payé : montant rendu, retrait « cancelled ».
     * Fonctionne même si le module PDV est coupé, pour ne jamais laisser un montant bloqué. Renvoie le nombre libéré.
     */
    public function releaseExpired(int $max = 500): int
    {
        $released = 0;

        PosWithdrawalCode::query()
            ->whereNull('paid_at')
            ->where('expires_at', '<=', now())
            ->whereHas('transaction', fn ($q) => $q->where('direction', PaymentDirection::Payout)
                ->where('provider', PosWithdrawalCodes::PROVIDER)
                ->where('status', PaymentStatus::Pending))
            ->with('transaction')
            ->orderBy('id')
            ->limit($max)
            ->get()
            ->each(function (PosWithdrawalCode $code) use (&$released) {
                if ($this->payouts->release($code->transaction, 'Code de retrait en point de vente expiré sans être payé')) {
                    $released++;
                }
            });

        return $released;
    }
}
