<?php

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\PointOfSale\Services\PosIdDocuments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Pièces verrouillées d'un joueur pour le retrait cash, côté Super Admin (V2-H13, lot 3, spec § 2.5) : lecture
 * (pos.view) et changement d'un numéro (pos.manage, code MFA du moment, motif). Jamais le numéro complet ni son
 * empreinte dans les réponses : le type et les 4 derniers caractères seulement.
 */
class AdminPosIdDocumentController extends Controller
{
    public function __construct(private readonly PosIdDocuments $documents) {}

    public function index(User $user): JsonResponse
    {
        return response()->json(['data' => $this->documents->lockedFor($user)]);
    }

    public function update(Request $request, User $user, string $type): JsonResponse
    {
        $request->merge(['id_type' => $type]);
        $data = $request->validate([
            'id_type' => ['required', Rule::in(PosIdDocuments::typeValues())],
            'id_number' => ['required', 'string', 'max:40'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
        ]);

        $doc = $this->documents->replace($request->user(), $user, KycDocumentType::from($data['id_type']),
            $data['id_number'], trim($data['reason']), $data['code'], $request->session());

        return response()->json(['data' => [
            'id_type' => $doc->id_type->value,
            'last4' => $doc->id_number_last4,
            'locked_at' => $doc->locked_at->toIso8601String(),
        ]]);
    }
}
