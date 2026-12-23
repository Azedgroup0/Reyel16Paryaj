<?php

namespace App\Modules\PointOfSale\Models;

use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\Payments\Models\PaymentTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Code de retrait en point de vente (V2-H12, spec § 2.5) : rattaché à une transaction du circuit de retrait des joueurs,
 * qui porte le montant, le joueur et l'état. Le code est vérifié par son empreinte (HMAC-SHA256, G4) et gardé chiffré
 * (clé de l'application) pour que le joueur seul le revoie tant que le retrait attend (23/12). Pièce choisie par le
 * joueur à la demande : type, empreinte du numéro et 4 derniers caractères (V2-H13). Écrit seulement
 * par PosWithdrawalCodes. Jamais supprimé ; payé une seule fois (V2-H12, 2e partie b).
 *
 * @property int $id
 * @property int $payment_transaction_id
 * @property int $outlet_id
 * @property string $code_hash
 * @property Carbon $expires_at
 * @property int|null $paid_register_id
 * @property int|null $paid_by
 * @property int|null $counter_operation_id
 * @property string|null $id_last4
 * @property string|null $code_encrypted code en clair une fois déchiffré (cast encrypted)
 * @property KycDocumentType|null $id_type pièce choisie par le joueur à la demande
 * @property string|null $id_number_hash
 * @property string|null $id_number_last4
 * @property int $id_failures numéros de pièce faux saisis au guichet ; au MAX_ID_FAILURES-e, le code est bloqué
 * @property Carbon|null $paid_at
 * @property Carbon $created_at
 * @property-read PaymentTransaction $transaction
 * @property-read PosOutlet $outlet
 */
class PosWithdrawalCode extends Model
{
    public const UPDATED_AT = null;

    /** Numéros de pièce faux au guichet avant que le code soit bloqué (spec § 2.5, décidé le 23/12). */
    public const MAX_ID_FAILURES = 3;

    protected $fillable = ['payment_transaction_id', 'outlet_id', 'code_hash', 'expires_at', 'code_encrypted', 'id_type', 'id_number_hash', 'id_number_last4'];

    protected $hidden = ['code_hash', 'code_encrypted', 'id_number_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'code_encrypted' => 'encrypted',
            'id_type' => KycDocumentType::class,
            'id_failures' => 'integer',
            'paid_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Un code de retrait ne se supprime jamais.'));
        static::updating(function (self $code) {
            if ($code->getOriginal('paid_at') !== null || $code->isDirty(['payment_transaction_id', 'outlet_id', 'code_hash', 'expires_at', 'code_encrypted', 'id_type', 'id_number_hash', 'id_number_last4'])) {
                throw new LogicException('Un code de retrait ne change pas ; il est payé une seule fois.');
            }
        });
    }

    /** @return BelongsTo<PaymentTransaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'payment_transaction_id');
    }

    /** @return BelongsTo<PosOutlet, $this> */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(PosOutlet::class, 'outlet_id');
    }

    public function isPaid(): bool
    {
        return $this->paid_at !== null;
    }

    /** Trop de numéros de pièce faux : plus payable, le joueur annule et refait une demande. */
    public function isBlocked(): bool
    {
        return (int) $this->id_failures >= self::MAX_ID_FAILURES;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
