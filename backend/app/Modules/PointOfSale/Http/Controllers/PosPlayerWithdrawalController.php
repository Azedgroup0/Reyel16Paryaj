<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\Payments\Http\Resources\WithdrawalResource;
use App\Modules\PointOfSale\Enums\OutletStatus;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Services\PosIdDocuments;
use App\Modules\PointOfSale\Services\PosPlayerWithdrawals;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use App\Support\Http\ApiException;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Retrait en point de vente, côté joueur (V2-H12, 1re partie ; retrait cash V2-H13) : liste des PDV ouverts, pièces du
 * joueur, puis demande avec le PDV, le montant et la pièce choisie (type et numéro). Le code n'est jamais enregistré en
 * clair : il est renvoyé dans la réponse, puis seulement au joueur dans « Mes retraits » (chiffré en base).
 *
 * Pas de middleware « idempotent » sur la demande : il garde le corps de la réponse en base (idempotency_keys), donc
 * le code en clair. Le double clic est arrêté par la règle « un seul retrait en cours » (409) ; réponse perdue : le
 * joueur annule son retrait (montant rendu) et en demande un autre.
 */
class PosPlayerWithdrawalController extends Controller
{
    public function __construct(
        private readonly PosPlayerWithdrawals $withdrawals,
        private readonly PosIdDocuments $documents,
    ) {}

    /** PDV où retirer : ouverts seulement, sans donnée interne (Admin, compte technique). */
    public function outlets(): JsonResponse
    {
        $outlets = PosOutlet::where('status', OutletStatus::Active)->orderBy('name')->orderBy('id')->get()
            ->map(fn (PosOutlet $outlet) => self::outlet($outlet));

        return response()->json(['data' => $outlets]);
    }

    /** Pièce du KYC (présélectionnée) et numéros déjà verrouillés par type, masqués (4 derniers caractères). */
    public function idDocuments(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->documents->forPlayer($request->user())]);
    }

    public function store(Request $request): JsonResponse
    {
        $max = min((int) config('payments.withdrawals.max_minor'), (int) config('pos.operations.max_amount_minor'));

        $data = $request->validate([
            'outlet_id' => ['required', 'integer:strict', 'min:1'],
            'amount_minor' => ['required', 'integer:strict', 'min:'.(int) config('payments.withdrawals.min_minor'), 'max:'.$max],
            'id_type' => ['required', 'string', Rule::in(PosIdDocuments::typeValues())],
            'id_number' => ['required', 'string', 'max:40'],
        ]);
        $idNumber = PosIdDocuments::normalize($data['id_number'])
            ?? throw ValidationException::withMessages(['id_number' => __('Numéro de pièce invalide : 4 à 30 lettres ou chiffres.')]);

        // PDV inconnu ou fermé : même réponse, pour ne pas révéler les PDV inactifs.
        $outlet = PosOutlet::whereKey($data['outlet_id'])->where('status', OutletStatus::Active)->first()
            ?? throw new ApiException('outlet_not_active', __('Ce point de vente n\'est pas ouvert.'), 409);

        $result = $this->withdrawals->request(
            $request->user(),
            $outlet,
            Money::ofMinor($data['amount_minor'], (string) config('wallet.currency')),
            KycDocumentType::from($data['id_type']),
            $idNumber,
        );

        return response()->json(['data' => [
            'withdrawal' => (new WithdrawalResource($result['transaction']))->resolve($request),
            'code' => PosWithdrawalCodes::format($result['code']),
            'expires_at' => $result['expires_at']->toIso8601String(),
            'outlet' => self::outlet($result['outlet']),
            'id_document' => ['type' => $data['id_type'], 'last4' => PosIdDocuments::last4($idNumber)],
        ]], 201)->header('Cache-Control', 'no-store');
    }

    /** @return array{id: string, code: string, name: string, address: string|null} */
    private static function outlet(PosOutlet $outlet): array
    {
        return ['id' => (string) $outlet->id, 'code' => $outlet->code, 'name' => $outlet->name, 'address' => $outlet->address];
    }
}
