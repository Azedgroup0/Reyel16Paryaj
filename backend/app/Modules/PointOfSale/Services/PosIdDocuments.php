<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\PointOfSale\Models\PosPlayerIdDocument;
use App\Support\Http\ApiException;

/**
 * Pièce choisie par le joueur pour un retrait cash (V2-H13, spec § 2.5, décidé le 23/12).
 *
 * - Trois types au choix : passeport, permis de conduire, CIN. Pas de NIF (pas de photo).
 * - Numéro normalisé (espaces, tirets, points et barres ignorés, majuscules), 4 à 30 lettres ou chiffres ; jamais
 *   gardé en clair : empreinte HMAC-SHA256 (clé POS_CODE_KEY, comme les codes) et 4 derniers caractères.
 * - Numéro verrouillé par type : après le premier retrait cash payé avec un type (lot 2), un autre numéro de ce type
 *   est refusé dès la demande. Les autres types restent au choix.
 */
class PosIdDocuments
{
    /** @var list<KycDocumentType> */
    public const TYPES = [KycDocumentType::Passport, KycDocumentType::DrivingLicence, KycDocumentType::Cin];

    /** Numéro comparable : sans espaces, tirets, points ni barres, en majuscules ; null s'il n'est pas valable. */
    public static function normalize(string $number): ?string
    {
        $clean = strtoupper(preg_replace('/[\s\-.\/]+/u', '', $number) ?? '');

        return preg_match('/^[A-Z0-9]{4,30}$/', $clean) === 1 ? $clean : null;
    }

    public static function hash(string $normalized, string $key): string
    {
        return hash_hmac('sha256', $normalized, $key);
    }

    public static function last4(string $normalized): string
    {
        return substr($normalized, -4);
    }

    /** @return list<string> */
    public static function typeValues(): array
    {
        return array_map(fn (KycDocumentType $type) => $type->value, self::TYPES);
    }

    /** Numéro verrouillé pour ce type, ou null si ce type n'a jamais servi à un retrait cash payé. */
    public function locked(User $user, KycDocumentType $type): ?PosPlayerIdDocument
    {
        return PosPlayerIdDocument::where('user_id', $user->id)->where('id_type', $type->value)->first();
    }

    /**
     * Refuse un numéro différent de celui verrouillé pour ce type (le joueur ne peut pas en donner un autre).
     *
     * @throws ApiException id_document_locked
     */
    public function assertAllowed(User $user, KycDocumentType $type, string $hash): void
    {
        $locked = $this->locked($user, $type);
        if ($locked !== null && ! hash_equals($locked->id_number_hash, $hash)) {
            throw new ApiException('id_document_locked',
                __('Un autre numéro est déjà enregistré pour cette pièce sur votre compte. Pour le changer, contactez le support.'),
                409, ['id_type' => $type->value, 'last4' => $locked->id_number_last4]);
        }
    }

    /**
     * Pièces du joueur pour l'écran de retrait : type de la pièce de son KYC (présélectionnée) et numéros verrouillés,
     * masqués.
     *
     * @return array{kyc_document_type: string|null, locked: list<array{id_type: string, last4: string, locked_at: string}>}
     */
    public function forPlayer(User $user): array
    {
        $kyc = PosWithdrawalCodes::validatedDocument($user);

        return [
            'kyc_document_type' => $kyc !== null && in_array($kyc, self::TYPES, true) ? $kyc->value : null,
            'locked' => PosPlayerIdDocument::where('user_id', $user->id)->orderBy('id')->get()
                ->map(fn (PosPlayerIdDocument $doc) => [
                    'id_type' => $doc->id_type->value,
                    'last4' => $doc->id_number_last4,
                    'locked_at' => $doc->locked_at->toIso8601String(),
                ])->values()->all(),
        ];
    }
}
