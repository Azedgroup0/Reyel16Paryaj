<?php

namespace App\Modules\PointOfSale\Models;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Numéro de pièce verrouillé pour un joueur et un type de pièce (retrait cash, spec § 2.5, décidé le 23/12) : celui du
 * premier retrait cash payé avec ce type. Seules l'empreinte (HMAC-SHA256, POS_CODE_KEY) et les 4 derniers caractères
 * sont gardés. Jamais supprimé ; changé seulement par le Super Admin, avec motif (lot 3).
 *
 * @property int $id
 * @property int $user_id
 * @property KycDocumentType $id_type
 * @property string $id_number_hash
 * @property string $id_number_last4
 * @property int|null $locked_by_transaction_id
 * @property Carbon $locked_at
 */
class PosPlayerIdDocument extends Model
{
    protected $fillable = ['user_id', 'id_type', 'id_number_hash', 'id_number_last4', 'locked_by_transaction_id', 'locked_at'];

    protected $hidden = ['id_number_hash'];

    protected function casts(): array
    {
        return [
            'id_type' => KycDocumentType::class,
            'locked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Un numéro de pièce verrouillé ne se supprime jamais.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
