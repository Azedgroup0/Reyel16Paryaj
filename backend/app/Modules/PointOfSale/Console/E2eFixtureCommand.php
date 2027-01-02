<?php

namespace App\Modules\PointOfSale\Console;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\KycSubmissionStatus;
use App\Modules\IdentityAccess\Models\KycSubmission;
use App\Modules\IdentityAccess\Services\Totp;
use App\Modules\Payments\Enums\PaymentDirection;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Données du parcours du caissier, pour les tests de bout en bout (V2-H23, e2e/tests/caissier.spec.ts) :
 *
 *   php artisan pos:e2e-fixture   → {"outlet_id":…,"register_id":…,"cashier":{…},"customer_phone":"…","withdrawal_code":"…"}
 *
 * Un PDV actif neuf, une caisse C1, un caissier (mot de passe et MFA déjà activé, secret rendu pour calculer les codes)
 * autorisé au dépôt et au retrait, un joueur au KYC validé et un code de retrait de 1 500 HTG (validation de
 * l'Admin PDV demandée ou non selon le seuil des paramètres PDV). La création du code par le joueur (V2-H12, 1re partie) n'existe pas encore : il est créé ici.
 * Faker (dépendance de développement) est requis : la commande sert à la CI et aux piles de développement.
 * Refusé en production, module éteint, retraits suspendus ou sans POS_CODE_KEY.
 */
class E2eFixtureCommand extends Command
{
    protected $signature = 'pos:e2e-fixture';

    protected $description = 'Crée un PDV, un caissier et un client pour le test de bout en bout du caissier (hors production)';

    public function handle(PosWithdrawalCodes $codes): int
    {
        if (app()->isProduction()) {
            $this->error('Refusé en production.');

            return self::FAILURE;
        }
        if (! config('pos.enabled')) {
            $this->error('Module des points de vente éteint (PDV_ENABLED=false).');

            return self::FAILURE;
        }
        if (! config('payments.withdrawals.enabled')) {
            $this->error('Retraits suspendus (PAYMENTS_WITHDRAWALS_ENABLED=false) : le code de retrait ne pourrait pas être lu.');

            return self::FAILURE;
        }

        $run = Str::lower(Str::random(8));
        $password = 'Caisse-E2E-'.$run;
        $secret = Totp::generateSecret();

        $fixture = DB::transaction(function () use ($codes, $run, $password, $secret) {
            $admin = User::factory()->create(['account_type' => AccountType::PosAdmin, 'name' => 'Admin PDV E2E',
                'email' => "admin-pdv-{$run}@e2e.test", 'phone' => $this->freePhone()]);
            $cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Caissier E2E',
                'email' => "caissier-{$run}@e2e.test", 'phone' => $this->freePhone(), 'password' => $password]);
            $cashier->forceFill(['mfa_secret' => $secret, 'mfa_confirmed_at' => now()])->save();

            $phone = $this->freePhone();
            $customer = User::factory()->create(['name' => 'Marie E2E', 'phone' => $phone, 'email' => "client-{$run}@e2e.test"]);
            $customer->profile()->create(['first_name' => 'Marie', 'last_name' => 'Essai', 'birth_date' => '1990-01-01', 'country' => 'HT']);
            $customer->forceFill(['kyc_status' => KycStatus::Approved])->save();
            (new KycSubmission)->forceFill(['user_id' => $customer->id, 'document_type' => KycDocumentType::Cin->value,
                'status' => KycSubmissionStatus::Approved->value, 'decided_at' => now(), 'decision_reason' => 'Test de bout en bout'])->save();

            $outlet = PosOutlet::create(['code' => 'E2E-'.Str::upper(Str::random(6)), 'name' => 'PDV E2E '.$run,
                'status' => 'active', 'admin_user_id' => $admin->id, 'created_by' => $admin->id]);
            $register = PosRegister::create(['outlet_id' => $outlet->id, 'code' => 'C1', 'name' => 'Caisse 1', 'status' => 'active']);
            PosStaff::create(['user_id' => $cashier->id, 'outlet_id' => $outlet->id, 'created_by' => $admin->id]);
            $assignment = PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $cashier->id, 'assigned_by' => $admin->id]);
            foreach ([PosOperation::Deposit, PosOperation::Withdrawal] as $operation) {
                PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => $operation, 'granted_by' => $admin->id]);
            }

            $withdrawal = (new PaymentTransaction)->forceFill(['user_id' => $customer->id, 'provider' => 'pos',
                'direction' => PaymentDirection::Payout, 'status' => PaymentStatus::Pending, 'amount_minor' => 1_500_00,
                'currency' => 'HTG', 'reference' => 'wd_e2e_'.$run]);
            $withdrawal->save();

            return [
                'outlet_id' => $outlet->id,
                'register_id' => $register->id,
                'cashier' => ['email' => $cashier->email, 'password' => $password, 'mfa_secret' => $secret],
                'customer_phone' => $phone,
                'withdrawal_code' => $codes->issue($withdrawal, $outlet),
            ];
        });

        $this->line(json_encode($fixture, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /** Numéro local à 8 chiffres qu'aucun compte n'utilise. */
    private function freePhone(): string
    {
        do {
            $phone = '3'.str_pad((string) random_int(0, 9_999_999), 7, '0', STR_PAD_LEFT);
        } while (User::where('phone', $phone)->exists());

        return $phone;
    }
}
