<?php

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\IdentityAccess\Services\MfaService;
use App\Modules\Notifications\Services\PlayerNotifier;
use App\Modules\PointOfSale\Http\Resources\PosWithdrawalCodeResource;
use App\Modules\PointOfSale\Models\PosPlayerIdDocument;
use App\Support\Http\ApiException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * Pièce choisie par le joueur pour un retrait cash (V2-H13, spec § 2.5, décidé le 23/12).
 *
 * - Trois types au choix : passeport, permis de conduire, CIN. Pas de NIF (pas de photo).
 * - Numéro normalisé (espaces, tirets, points et barres ignorés, majuscules), 4 à 30 lettres ou chiffres ; jamais
 *   gardé en clair : empreinte HMAC-SHA256 (clé POS_CODE_KEY, comme les codes) et 4 derniers caractères.
 * - Numéro verrouillé par type : après le premier retrait cash payé avec un type (lot 2), un autre numéro de ce type
 *   est refusé dès la demande. Les autres types restent au choix.
 * - Changement d'un numéro verrouillé (lot 3, spec § 2.5) : Super Admin seul (pos.manage), code MFA du moment et motif ;
 *   audit avec les numéros masqués, joueur prévenu. Un code déjà demandé avec l'ancien numéro est refusé au guichet.
 */
class PosIdDocuments
{
    public function __construct(
        private readonly MfaService $mfa,
        private readonly AuditLogger $audit,
        private readonly PlayerNotifier $notifier,
    ) {}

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

    /**
     * Pièces verrouillées d'un joueur pour le Super Admin : type et 4 derniers caractères, jamais le numéro ni l'empreinte.
     *
     * @return list<array{id_type: string, last4: string, locked_at: string}>
     */
    public function lockedFor(User $player): array
    {
        return PosPlayerIdDocument::where('user_id', $player->id)->orderBy('id')->get()
            ->map(fn (PosPlayerIdDocument $doc) => [
                'id_type' => $doc->id_type->value,
                'last4' => $doc->id_number_last4,
                'locked_at' => $doc->locked_at->toIso8601String(),
            ])->values()->all();
    }

    /**
     * Remplace le numéro verrouillé d'un type de pièce (passeport renouvelé, carte perdue) : Super Admin seul, jamais au
     * comptoir. Contrôles d'abord (un code MFA n'est consommé que pour un changement possible), puis le code MFA du
     * moment (anti-rejeu, échecs comptés et tracés par MfaService), puis le changement sous verrou, l'audit et l'avis.
     *
     * @throws ApiException id_document_not_locked | id_number_invalid | id_document_same_number | invalid_mfa_code
     */
    public function replace(User $admin, User $player, KycDocumentType $type, string $idNumber, string $reason, string $mfaCode, Session $session): PosPlayerIdDocument
    {
        $normalized = self::normalize($idNumber)
            ?? throw new ApiException('id_number_invalid', __('Numéro de pièce invalide : 4 à 30 lettres ou chiffres.'), 422);
        $key = PosWithdrawalCodes::key() ?? throw PosWithdrawalCodes::unavailable();
        $hash = self::hash($normalized, $key);
        $this->assertReplaceable($player, $type, $hash);

        $this->mfa->confirmCode($admin, $mfaCode, $session);

        $doc = DB::transaction(function () use ($admin, $player, $type, $hash, $normalized, $reason) {
            $doc = PosPlayerIdDocument::where('user_id', $player->id)->where('id_type', $type->value)->lockForUpdate()->first();
            $this->assertReplaceable($player, $type, $hash, $doc);
            $old = $doc->id_number_last4;

            $doc->forceFill([
                'id_number_hash' => $hash,
                'id_number_last4' => self::last4($normalized),
                'locked_by_transaction_id' => null,
                'locked_at' => now(),
            ])->save();

            $this->audit->record(AuditAction::PosIdDocumentChanged, $player,
                before: ['id_type' => $type->value, 'id_number' => '••••'.$old],
                after: ['id_type' => $type->value, 'id_number' => '••••'.$doc->id_number_last4],
                reason: $reason, actor: $admin);

            return $doc;
        });

        $label = PosWithdrawalCodeResource::DOCUMENT_LABELS[$type->value] ?? $type->value;
        $this->notifier->idDocumentChanged($player, mb_strtolower(mb_substr($label, 0, 1)).mb_substr($label, 1), $doc->id_number_last4);

        return $doc;
    }

    /** @throws ApiException id_document_not_locked | id_document_same_number */
    private function assertReplaceable(User $player, KycDocumentType $type, string $hash, ?PosPlayerIdDocument $doc = null): void
    {
        $doc ??= $this->locked($player, $type);
        if ($doc === null) {
            throw new ApiException('id_document_not_locked', __('Aucun numéro n\'est enregistré pour cette pièce : rien à changer.'), 404);
        }
        if (hash_equals($doc->id_number_hash, $hash)) {
            throw new ApiException('id_document_same_number', __('Ce numéro est déjà celui enregistré pour cette pièce.'), 422);
        }
    }
}
