<?php

namespace App\Modules\PointOfSale\Http\Requests;

use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Paiement d'un retrait au guichet (V2-H12, 2e partie b ; retrait cash V2-H13, spec § 2.5, étape 9) : le code dicté par
 * le client, le numéro complet de la pièce présentée (comparé par le serveur à celui donné par le joueur, jamais gardé
 * en clair) et, à la 1re utilisation d'une pièce, la case « Nom et date de naissance vérifiés ». Le montant est celui
 * de la demande du joueur : jamais envoyé par le guichet, comme le PDV, la caisse ou le caissier.
 */
class PosWithdrawalPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Droits : PosOperationGate (conditions du retrait).
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return array_fill_keys([...PosOperationRequest::FORBIDDEN, 'amount_minor', 'currency', 'id_last4'], ['prohibited']) + [
            'code' => ['required', 'string', 'max:30'],
            'id_number' => ['required', 'string', 'max:40'],
            'identity_checked' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            '*.prohibited' => __('Ce champ est fixé par le serveur et ne peut pas être envoyé.'),
        ];
    }

    public function code(): string
    {
        return (string) $this->validated('code');
    }

    /** Numéro tel que saisi : normalisé et comparé par PosWithdrawalPayments. */
    public function idNumber(): string
    {
        return (string) $this->validated('id_number');
    }

    public function identityChecked(): bool
    {
        return (bool) $this->validated('identity_checked', false);
    }

    public function idempotencyKey(): string
    {
        return strtolower((string) $this->header(RequireIdempotencyKey::HEADER));
    }
}
