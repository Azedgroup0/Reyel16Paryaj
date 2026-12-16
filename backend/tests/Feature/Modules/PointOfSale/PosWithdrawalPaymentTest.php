<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\IdentityAccess\Enums\KycStatus;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Models\KycSubmission;
use App\Modules\IdentityAccess\Services\Totp;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentTransaction;
use App\Modules\PointOfSale\Enums\PosOperation;
use App\Modules\PointOfSale\Models\PosAssignmentPermission;
use App\Modules\PointOfSale\Models\PosCashMovement;
use App\Modules\PointOfSale\Models\PosCounterOperation;
use App\Modules\PointOfSale\Models\PosOutlet;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosRegisterAssignment;
use App\Modules\PointOfSale\Models\PosStaff;
use App\Modules\PointOfSale\Models\PosWithdrawalCode;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Services\PosPlayerWithdrawals;
use App\Modules\Wallet\Enums\LedgerEntryType;
use App\Modules\Wallet\Models\LedgerEntry;
use App\Modules\Wallet\Services\LedgerService;
use App\Support\Money;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Paiement d'un retrait en point de vente au guichet (V2-H12, 2e partie b, spec § 2.5, étapes 6 et 7) : espèces
 * remises, retrait payé une seule fois, 4 derniers caractères de la pièce gardés, validation de l'Admin au-delà du
 * seuil (jamais payée par celui qui l'a donnée), et PDV suspendu sans décision possible (D2).
 */
class PosWithdrawalPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'cle-de-test-des-codes-de-retrait-0123456789abcdef';

    private const THRESHOLD = 2_000_00;

    private User $superAdmin;

    private User $admin;

    private string $secret;

    private User $cashier;

    private User $player;

    private PosOutlet $outlet;

    private PosRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['wallet.simulated' => true, 'pos.enabled' => true, 'payments.withdrawals.enabled' => true,
            'payments.withdrawals.require_kyc' => true, 'pos.withdrawal_codes.key' => self::KEY]);

        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create();
        $this->secret = Totp::generateSecret();
        $this->admin = User::factory()->create(['account_type' => AccountType::PosAdmin, 'name' => 'Paul Admin',
            'mfa_secret' => $this->secret, 'mfa_confirmed_at' => now()]);
        $this->cashier = User::factory()->create(['account_type' => AccountType::Cashier, 'name' => 'Jean Caissier']);
        $this->player = User::factory()->create(['phone' => '34123456', 'name' => 'Marie Dupont', 'kyc_status' => KycStatus::Approved]);
        $this->player->profile()->create(['first_name' => 'Marie', 'last_name' => 'Dupont', 'birth_date' => '1990-01-01', 'country' => 'HT']);
        KycSubmission::create(['user_id' => $this->player->id, 'document_type' => 'passport', 'status' => 'approved',
            'decided_by' => $this->superAdmin->id, 'decided_at' => now()->subDay(), 'decision_reason' => 'Pièce lisible']);
        $ledger = app(LedgerService::class);
        $ledger->creditSimulated($ledger->walletFor($this->player), Money::ofMinor(10_000_00, 'HTG'), 'test:gains');

        $this->outlet = PosOutlet::create(['code' => 'PDV-0001', 'name' => 'Delmas', 'status' => 'active',
            'admin_user_id' => $this->admin->id, 'created_by' => $this->superAdmin->id]);
        $this->register = $this->registerFor($this->cashier, 'C1');
        PosStaff::create(['user_id' => $this->cashier->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        app(PosCashSessionService::class)->open($this->cashier, $this->register, 5_000_00);

        // Seuil fixé : au-dessous, pas de validation de l'Admin.
        DB::table('pos_setting_versions')->insert(['version' => 1, 'values' => json_encode(['withdrawal_approval_threshold_minor' => self::THRESHOLD]),
            'changes' => '{}', 'reason' => 'Seuil de test', 'created_by' => $this->superAdmin->id, 'created_at' => now()]);
    }

    // ---------------------------------------------------------------- Paiement

    public function test_the_cashier_pays_once_and_gets_a_receipt(): void
    {
        $code = $this->request(400_00);
        $this->assertSame(9_600_00, $this->balance()); // réservé à la demande

        $key = (string) Str::uuid();
        $receipt = $this->pay($code, 'ab12', key: $key)->assertCreated()
            ->assertJsonPath('data.type', 'withdrawal')
            ->assertJsonPath('data.withdrawal_reference', PaymentTransaction::sole()->reference)
            ->assertJsonPath('data.amount_minor', 400_00)
            ->assertJsonPath('data.outlet.name', 'Delmas')
            ->assertJsonPath('data.register.code', 'C1')
            ->assertJsonPath('data.cashier.name', 'Jean Caissier')
            ->assertJsonPath('data.customer.display_name', 'Marie D.')
            ->assertJsonPath('data.replayed', false);
        $this->assertStringNotContainsString($code, $receipt->getContent());

        // Retrait payé dans Payments, sans nouveau débit du joueur.
        $transaction = PaymentTransaction::sole();
        $this->assertSame(PaymentStatus::Succeeded, $transaction->status);
        $this->assertSame($receipt->json('data.reference'), $transaction->metadata['counter_operation_reference']);
        $this->assertSame(9_600_00, $this->balance());
        $this->assertSame(1, LedgerEntry::where('type', LedgerEntryType::Withdrawal)->count());

        // Espèces sorties de la caisse, code payé avec tout son contexte.
        $operation = PosCounterOperation::sole();
        $this->assertSame(PosOperation::Withdrawal, $operation->type);
        $this->assertSame(-400_00, (int) PosCashMovement::where('reference', $operation->reference)->sole()->amount_minor);
        $paid = PosWithdrawalCode::sole();
        $this->assertSame('AB12', $paid->id_last4);
        $this->assertSame($this->register->id, $paid->paid_register_id);
        $this->assertSame($this->cashier->id, $paid->paid_by);
        $this->assertSame($operation->id, $paid->counter_operation_id);
        $this->assertNotNull($paid->paid_at);

        // Audit : l'opération au guichet (avec les 4 caractères) et le retrait payé.
        $log = AuditLog::where('action', AuditAction::PosWithdrawal->value)->sole();
        $this->assertSame('AB12', $log->after['id_last4']);
        $this->assertSame($transaction->reference, $log->after['withdrawal_reference']);
        $this->assertSame('Payé en espèces au point de vente', AuditLog::where('action', AuditAction::WithdrawalPaid->value)->sole()->reason);

        // Réponse perdue : la même clé renvoie le même reçu, rien n'est refait.
        $this->pay($code, 'ab12', key: $key)->assertCreated()->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.reference', $receipt->json('data.reference'));
        $this->assertSame(1, PosCashMovement::where('type', 'withdrawal')->count());

        // Le code est expiré pour de bon : jamais libéré, jamais rendu.
        $this->travel(25)->hours();
        $this->artisan('pos:expire-withdrawal-codes')->assertSuccessful();
        $this->assertSame(PaymentStatus::Succeeded, $transaction->fresh()->status);
        $this->assertSame(0, LedgerEntry::where('type', LedgerEntryType::Reversal)->count());
    }

    public function test_a_code_is_never_paid_twice_even_from_another_register(): void
    {
        $code = $this->request(400_00);
        $this->pay($code)->assertCreated();

        $this->pay($code)->assertUnprocessable()->assertJsonPath('error.code', 'withdrawal_code_invalid');

        $other = User::factory()->create(['account_type' => AccountType::Cashier]);
        PosStaff::create(['user_id' => $other->id, 'outlet_id' => $this->outlet->id, 'created_by' => $this->superAdmin->id]);
        $register = $this->registerFor($other, 'C2');
        app(PosCashSessionService::class)->open($other, $register, 5_000_00);
        $this->pay($code, register: $register, by: $other)->assertUnprocessable()->assertJsonPath('error.code', 'withdrawal_code_invalid');

        $this->assertSame(1, PosCounterOperation::count());
        $this->assertSame(1, PosCashMovement::where('type', 'withdrawal')->count());
    }

    public function test_an_expired_or_cancelled_withdrawal_is_not_paid(): void
    {
        $code = $this->request(400_00);
        $this->travel(24)->hours();
        $this->pay($code)->assertUnprocessable()->assertJsonPath('error.code', 'withdrawal_code_invalid');
        $this->artisan('pos:expire-withdrawal-codes')->assertSuccessful();
        $this->assertSame(10_000_00, $this->balance());

        $code = $this->request(300_00);
        $reference = PaymentTransaction::latest('id')->first()->reference;
        $this->forget();
        $this->actingAs($this->player)->postJson("/api/v1/payments/withdrawals/{$reference}/cancel", [], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
        $this->pay($code)->assertUnprocessable()->assertJsonPath('error.code', 'withdrawal_code_invalid');

        $this->assertSame(0, PosCounterOperation::count());
        $this->assertSame(10_000_00, $this->balance());
    }

    public function test_nothing_is_paid_when_withdrawals_are_off(): void
    {
        $code = $this->request(400_00);
        config(['payments.withdrawals.enabled' => false]);

        $this->pay($code)->assertStatus(409)->assertJsonPath('error.code', 'withdrawals_suspended');

        $this->assertSame(PaymentStatus::Pending, PaymentTransaction::sole()->status);
        $this->assertSame(0, PosCounterOperation::count());
    }

    public function test_the_drawer_must_hold_the_cash(): void
    {
        $code = $this->request(1_900_00);
        DB::table('pos_cash_movements')->insert(['session_id' => DB::table('pos_cash_sessions')->value('id'), 'register_id' => $this->register->id,
            'type' => 'withdrawal', 'amount_minor' => -4_000_00, 'currency' => 'HTG', 'reference' => 'test-sortie', 'created_by' => $this->cashier->id,
            'created_at' => now()]);

        $this->pay($code)->assertStatus(409)->assertJsonPath('error.code', 'insufficient_cash');

        $this->assertSame(PaymentStatus::Pending, PaymentTransaction::sole()->status);
        $this->assertNull(PosWithdrawalCode::sole()->paid_at);
        $this->assertSame(1, AuditLog::where('action', AuditAction::PosOperationRefused->value)->where('metadata->code', 'insufficient_cash')->count());
    }

    // ---------------------------------------------------------------- Validation de l'Admin PDV (§ 2.4)

    public function test_above_the_threshold_the_admin_must_approve_first(): void
    {
        $code = $this->request(2_500_00);

        $this->pay($code)->assertStatus(409)->assertJsonPath('error.code', 'withdrawal_approval_required');
        $this->assertSame(1, AuditLog::where('action', AuditAction::PosOperationRefused->value)->where('metadata->code', 'withdrawal_approval_required')->count());

        $this->approve($code);
        $this->pay($code)->assertCreated();
        $this->assertSame(PaymentStatus::Succeeded, PaymentTransaction::sole()->status);
    }

    public function test_the_admin_who_approved_cannot_pay_it_himself(): void
    {
        $code = $this->request(2_500_00);
        $this->approve($code);

        // L'Admin attribué à une caisse y agit comme caissier (spec § 1.1) : mais pas pour ce retrait.
        $register = $this->registerFor($this->admin, 'C2');
        app(PosCashSessionService::class)->open($this->admin, $register, 5_000_00);
        $this->pay($code, register: $register, by: $this->admin)->assertForbidden()->assertJsonPath('error.code', 'withdrawal_payer_is_approver');

        $this->assertSame(0, PosCounterOperation::count());
        $this->pay($code)->assertCreated(); // le caissier, lui, peut payer
    }

    // ---------------------------------------------------------------- Droits et champs

    public function test_the_withdrawal_permission_is_required(): void
    {
        $code = $this->request(400_00);
        PosAssignmentPermission::query()->delete();

        $this->pay($code)->assertForbidden()->assertJsonPath('error.code', 'operation_not_permitted');
        $this->assertSame(0, PosCounterOperation::count());
    }

    public function test_the_fields_are_checked_and_the_amount_never_comes_from_the_counter(): void
    {
        $code = $this->request(400_00);

        foreach (['12', '12345', '12-3', 'ÉÉÉÉ', ''] as $wrong) {
            $this->pay($code, $wrong)->assertUnprocessable()->assertJsonPath('error.code', 'validation_failed');
        }
        $this->forget();
        $this->actingAsVerifiedAdmin($this->cashier)->postJson($this->payUrl(), ['code' => $code, 'id_last4' => '1234', 'amount_minor' => 1_00],
            ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('amount_minor', 'error.details');
        $this->forget();
        $this->actingAsVerifiedAdmin($this->cashier)->postJson($this->payUrl(), ['code' => $code, 'id_last4' => '1234'])->assertStatus(428);

        $this->assertSame(0, PosCounterOperation::count());
    }

    // ---------------------------------------------------------------- D2 : PDV suspendu

    public function test_a_suspended_outlet_admin_cannot_decide(): void
    {
        $code = $this->request(2_500_00);
        $id = $this->ask($code)->assertCreated()->json('data.id');
        $this->outlet->forceFill(['status' => 'suspended'])->save();

        $this->decide($id, 'approve')->assertStatus(409)->assertJsonPath('error.code', 'outlet_not_active');
        $this->decide($id, 'refuse')->assertStatus(409)->assertJsonPath('error.code', 'outlet_not_active');

        $this->assertSame('pending', DB::table('pos_withdrawal_approvals')->value('status'));
        $this->assertSame(2, AuditLog::where('action', AuditAction::PosAdminActionRefused->value)->count());
    }

    // ---------------------------------------------------------------- Outils

    private function registerFor(User $user, string $code): PosRegister
    {
        $register = PosRegister::create(['outlet_id' => $this->outlet->id, 'code' => $code, 'name' => "Caisse {$code}", 'status' => 'active']);
        $assignment = PosRegisterAssignment::create(['register_id' => $register->id, 'user_id' => $user->id, 'assigned_by' => $this->superAdmin->id]);
        PosAssignmentPermission::create(['assignment_id' => $assignment->id, 'operation' => PosOperation::Withdrawal, 'granted_by' => $this->superAdmin->id]);

        return $register;
    }

    /** Demande du joueur (V2-H12, 1re partie) : montant réservé et code, comme dans la vraie vie. */
    private function request(int $amount): string
    {
        return app(PosPlayerWithdrawals::class)->request($this->player, $this->outlet, Money::ofMinor($amount, 'HTG'))['code'];
    }

    private function payUrl(?PosRegister $register = null): string
    {
        return "/api/v1/pos/outlets/{$this->outlet->id}/registers/".($register ?? $this->register)->id.'/withdrawals';
    }

    private function pay(string $code, string $last4 = '4321', ?PosRegister $register = null, ?User $by = null, ?string $key = null): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($by ?? $this->cashier)->postJson($this->payUrl($register), ['code' => $code, 'id_last4' => $last4],
            ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function ask(string $code): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($this->cashier)->postJson(
            "/api/v1/pos/outlets/{$this->outlet->id}/registers/{$this->register->id}/withdrawal-approvals", ['code' => $code],
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function approve(string $code): void
    {
        $id = $this->ask($code)->assertCreated()->json('data.id');
        $this->decide($id, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    }

    private function decide(string $id, string $decision): TestResponse
    {
        $this->forget();
        $body = ['reason' => 'Pièce et visage vérifiés'] + ($decision === 'approve' ? ['code' => Totp::codeAt($this->secret, intdiv(time(), Totp::PERIOD))] : []);

        return $this->actingAsVerifiedAdmin($this->admin)->postJson("/api/v1/pos/outlets/{$this->outlet->id}/withdrawal-approvals/{$id}/{$decision}", $body,
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function balance(): int
    {
        $ledger = app(LedgerService::class);

        return $ledger->balance($ledger->walletFor($this->player))->minor;
    }

    private function forget(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
