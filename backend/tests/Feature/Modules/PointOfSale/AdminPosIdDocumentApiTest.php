<?php

namespace Tests\Feature\Modules\PointOfSale;

use App\Models\User;
use App\Modules\Audit\Enums\AuditAction;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\IdentityAccess\Enums\KycDocumentType;
use App\Modules\IdentityAccess\Enums\RoleSlug;
use App\Modules\IdentityAccess\Services\Totp;
use App\Modules\Notifications\Enums\NotificationType;
use App\Modules\Notifications\Models\PlayerNotification;
use App\Modules\PointOfSale\Models\PosPlayerIdDocument;
use App\Modules\PointOfSale\Services\PosIdDocuments;
use App\Support\Http\ApiException;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Changement d'un numéro de pièce verrouillé par le Super Admin (V2-H13, lot 3, spec § 2.5) : pos.manage seul, code MFA
 * du moment et motif, numéros masqués dans l'audit et les réponses, joueur prévenu, ancien numéro refusé ensuite.
 */
class AdminPosIdDocumentApiTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'cle-de-test-des-codes-de-retrait-0123456789abcdef';

    private const REASON = 'Passeport renouvelé, nouvelle pièce vue par le support';

    private User $superAdmin;

    private string $secret;

    private User $player;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        config(['pos.enabled' => true, 'pos.withdrawal_codes.key' => self::KEY]);

        $this->secret = Totp::generateSecret();
        $this->superAdmin = User::factory()->withRole(RoleSlug::SuperAdmin)->create(['mfa_secret' => $this->secret, 'mfa_confirmed_at' => now()]);
        $this->player = User::factory()->create(['name' => 'Marie Dupont']);
    }

    public function test_the_super_admin_sees_the_locked_numbers_masked(): void
    {
        $this->lock('passport', 'RD1234567');
        $this->lock('cin', '001-234-5678');

        $response = $this->actingAsVerifiedAdmin($this->superAdmin)->getJson($this->url())->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id_type', 'passport')->assertJsonPath('data.0.last4', '4567')
            ->assertJsonPath('data.1.id_type', 'cin')->assertJsonPath('data.1.last4', '5678');
        $this->assertStringNotContainsString('RD1234567', $response->getContent());
        $this->assertStringNotContainsString(hash_hmac('sha256', 'RD1234567', self::KEY), $response->getContent());
    }

    public function test_the_super_admin_replaces_a_number_with_mfa_and_a_reason(): void
    {
        $this->lock('passport', 'RD1234567');

        $response = $this->replace('passport', 'rd 765-4321')->assertOk()
            ->assertJsonPath('data.id_type', 'passport')->assertJsonPath('data.last4', '4321');
        $this->assertStringNotContainsString('RD7654321', $response->getContent());

        $doc = PosPlayerIdDocument::sole();
        $this->assertSame(hash_hmac('sha256', 'RD7654321', self::KEY), $doc->id_number_hash);
        $this->assertSame('4321', $doc->id_number_last4);
        $this->assertNull($doc->locked_by_transaction_id);

        $log = AuditLog::where('action', AuditAction::PosIdDocumentChanged)->sole();
        $this->assertSame($this->superAdmin->id, $log->actor_id);
        $this->assertSame($this->player->id, (int) $log->subject_id);
        $this->assertSame(self::REASON, $log->reason);
        $this->assertSame(['id_type' => 'passport', 'id_number' => '••••4567'], $log->before);
        $this->assertSame(['id_type' => 'passport', 'id_number' => '••••4321'], $log->after);
        $this->assertStringNotContainsString('RD7654321', json_encode($log->toArray()));

        $notice = PlayerNotification::where('user_id', $this->player->id)->where('type', NotificationType::IdDocumentChanged->value)->sole();
        $this->assertStringContainsString('passeport', $notice->body);
        $this->assertStringContainsString('••••4321', $notice->body);
    }

    public function test_after_the_change_the_old_number_is_refused_and_the_new_one_accepted(): void
    {
        $this->lock('passport', 'RD1234567');
        $this->replace('passport', 'RD7654321')->assertOk();

        $documents = app(PosIdDocuments::class);
        $documents->assertAllowed($this->player, KycDocumentType::Passport, hash_hmac('sha256', 'RD7654321', self::KEY));
        try {
            $documents->assertAllowed($this->player, KycDocumentType::Passport, hash_hmac('sha256', 'RD1234567', self::KEY));
            $this->fail('L\'ancien numéro devait être refusé.');
        } catch (ApiException $e) {
            $this->assertSame('id_document_locked', $e->errorCode);
        }
    }

    public function test_a_wrong_mfa_code_changes_nothing(): void
    {
        $this->lock('passport', 'RD1234567');

        $this->replace('passport', 'RD7654321', mfa: '000000')->assertStatus(422)->assertJsonPath('error.code', 'invalid_mfa_code');

        $this->assertSame('4567', PosPlayerIdDocument::sole()->id_number_last4);
        $this->assertSame(0, AuditLog::where('action', AuditAction::PosIdDocumentChanged)->count());
        $this->assertSame(0, PlayerNotification::where('type', NotificationType::IdDocumentChanged->value)->count());
    }

    public function test_refusals_before_the_mfa_code_is_used(): void
    {
        $this->lock('passport', 'RD1234567');

        // Même numéro : rien à changer.
        $this->replace('passport', 'RD-1234567')->assertStatus(422)->assertJsonPath('error.code', 'id_document_same_number');
        // Type jamais verrouillé : rien à changer.
        $this->replace('cin', '0012345678')->assertStatus(404)->assertJsonPath('error.code', 'id_document_not_locked');
        // NIF : pas un type du retrait cash.
        $this->replace('nif', '0012345678')->assertStatus(422)->assertJsonValidationErrors('id_type', 'error.details');
        // Numéro trop court, motif trop court, code MFA mal formé.
        $this->replace('passport', 'A1')->assertStatus(422)->assertJsonPath('error.code', 'id_number_invalid');
        $this->replace('passport', 'RD7654321', reason: 'non')->assertStatus(422)->assertJsonValidationErrors('reason', 'error.details');
        $this->replace('passport', 'RD7654321', mfa: '12')->assertStatus(422)->assertJsonValidationErrors('code', 'error.details');

        $this->assertSame('4567', PosPlayerIdDocument::sole()->id_number_last4);
        $this->assertSame(0, AuditLog::where('action', AuditAction::MfaFailed)->count());
    }

    public function test_only_the_super_admin_can_change_a_number(): void
    {
        $this->lock('passport', 'RD1234567');
        $compliance = User::factory()->withRole(RoleSlug::Compliance)->create();

        // Conformité : voit (pos.view), ne change pas (pos.manage).
        $this->actingAsVerifiedAdmin($compliance)->getJson($this->url())->assertOk();
        $this->forget();
        $this->actingAsVerifiedAdmin($compliance)->putJson($this->url('passport'),
            ['id_number' => 'RD7654321', 'reason' => self::REASON, 'code' => '123456'], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertForbidden();
        $this->forget();

        // Le joueur lui-même : jamais.
        $this->actingAs($this->player)->getJson($this->url())->assertForbidden();

        $this->assertSame('4567', PosPlayerIdDocument::sole()->id_number_last4);
    }

    public function test_hidden_while_the_module_is_off(): void
    {
        config(['pos.enabled' => false]);

        $this->actingAsVerifiedAdmin($this->superAdmin)->getJson($this->url())->assertNotFound();
    }

    private function url(?string $type = null): string
    {
        return "/api/v1/admin/pos/players/{$this->player->id}/id-documents".($type !== null ? "/{$type}" : '');
    }

    private function replace(string $type, string $number, ?string $mfa = null, ?string $reason = null): TestResponse
    {
        $this->forget();

        return $this->actingAsVerifiedAdmin($this->superAdmin)->putJson($this->url($type), [
            'id_number' => $number, 'reason' => $reason ?? self::REASON, 'code' => $mfa ?? Totp::codeAt($this->secret, intdiv(time(), Totp::PERIOD)),
        ], ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function lock(string $type, string $number): PosPlayerIdDocument
    {
        $normalized = PosIdDocuments::normalize($number);

        return PosPlayerIdDocument::create(['user_id' => $this->player->id, 'id_type' => $type,
            'id_number_hash' => hash_hmac('sha256', $normalized, self::KEY), 'id_number_last4' => substr($normalized, -4), 'locked_at' => now()]);
    }

    private function forget(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }
}
