<?php

namespace App\Modules\PointOfSale\Http\Resources;

use App\Models\User;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Services\PosCustomers;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Reçu d'un retrait payé au guichet (V2-H12, 2e partie b) : référence de l'opération et du retrait, date, PDV, caisse,
 * caissier, client masqué et montant remis. Jamais le code, la pièce ni le solde du client.
 *
 * @mixin PosCounterOperation
 */
class PosWithdrawalReceiptResource extends JsonResource
{
    public function __construct(PosCounterOperation $operation, private readonly PaymentTransaction $withdrawal, private readonly User $customer)
    {
        parent::__construct($operation);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'reference' => $this->reference,
            'type' => $this->type->value,
            'withdrawal_reference' => $this->withdrawal->reference,
            'created_at' => $this->created_at->toIso8601String(),
            'outlet' => ['code' => $this->outlet->code, 'name' => $this->outlet->name],
            'register' => ['code' => $this->register->code],
            'cashier' => ['name' => $this->cashier->name],
            'customer' => [
                'display_name' => PosCustomers::displayName($this->customer),
                'phone_masked' => PosCustomers::maskPhone($this->customer->phone),
            ],
            'amount_minor' => $this->amount_minor,
            'currency' => $this->currency,
            'replayed' => $this->replayed,
        ];
    }
}
