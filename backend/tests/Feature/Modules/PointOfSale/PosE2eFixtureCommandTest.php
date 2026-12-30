<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\IdentityAccess\Enums\AccountType;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Services\PosCashSessionService;
use App\Modules\PointOfSale\Services\PosWithdrawalCodes;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Données du test de bout en bout du caissier (pos:e2e-fixture, V2-H23). */
class PosE2eFixtureCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true, 'payments.withdrawals.enabled' => true, 'pos.withdrawal_codes.key' => str_repeat('k', 64)]);
    }

    public function test_it_creates_a_ready_cashier_and_a_readable_withdrawal_code(): void
    {
        $this->assertSame(0, Artisan::call('pos:e2e-fixture'));
        $fixture = json_decode(trim(Artisan::output()), true);

        $cashier = User::where('email', $fixture['cashier']['email'])->firstOrFail();
        $this->assertSame(AccountType::Cashier, $cashier->account_type);
        $this->assertTrue(Hash::check($fixture['cashier']['password'], $cashier->password));
        $this->assertSame($fixture['cashier']['mfa_secret'], $cashier->mfa_secret);
        $this->assertNotNull($cashier->mfa_confirmed_at);

        // Le caissier peut ouvrir sa caisse puis lire le code : tout est en place pour le parcours.
        $register = PosRegister::findOrFail($fixture['register_id']);
        app(PosCashSessionService::class)->open($cashier, $register, 2_000_00);
        $read = app(PosWithdrawalCodes::class)->lookup($cashier, $register, $fixture['withdrawal_code']);
        $this->assertSame(1_500_00, $read['transaction']->amount_minor);
        $this->assertSame($fixture['customer_phone'], $read['customer']->phone);
    }

    public function test_it_is_refused_when_the_module_is_off(): void
    {
        config(['pos.enabled' => false]);

        $this->assertSame(1, Artisan::call('pos:e2e-fixture'));
        $this->assertSame(0, User::where('account_type', AccountType::Cashier)->count());
    }
}
