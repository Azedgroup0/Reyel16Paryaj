<?php

namespace App\Modules\PointOfSale\Http\Requests;

use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Paiement d'un retrait au guichet (V2-H12, 2e partie b, spec § 2.5, étape 6) : le code dicté par le client et les
 * 4 derniers caractères de la pièce présentée (chiffres ou lettres : un passeport en contient, décidé le 15/12). Le
 * montant est celui de la demande du joueur : jamais envoyé par le guichet, comme le PDV, la caisse ou le caissier.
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
        return array_fill_keys([...PosOperationRequest::FORBIDDEN, 'amount_minor', 'currency', 'id_number'], ['prohibited']) + [
            'code' => ['required', 'string', 'max:30'],
            'id_last4' => ['required', 'string', 'regex:/^[0-9A-Za-z]{4}$/'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'id_last4.regex' => __('Saisissez les 4 derniers caractères du numéro de la pièce (chiffres ou lettres).'),
            '*.prohibited' => __('Ce champ est fixé par le serveur et ne peut pas être envoyé.'),
        ];
    }

    public function code(): string
    {
        return (string) $this->validated('code');
    }

    public function idLast4(): string
    {
        return strtoupper((string) $this->validated('id_last4'));
    }

    public function idempotencyKey(): string
    {
        return strtolower((string) $this->header(RequireIdempotencyKey::HEADER));
    }
}
