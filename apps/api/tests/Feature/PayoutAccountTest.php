<?php

namespace Tests\Feature;

use App\Modules\Shared\Http\Middleware\AuthenticateWithExternalService;
use App\Modules\Shared\Services\PayloadDecryptionService;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PayoutAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->employee = User::create([
            'auth_id' => 201,
            'name' => 'Juan Dela Cruz',
            'first_name' => 'Juan',
            'last_name' => 'Dela Cruz',
            'email' => 'juan.delacruz@sbsi.com',
            'role' => 'employee',
            'department' => 'Operations',
            'grade' => 'L2',
            'contact_number' => '+63 917 111 2222',
        ]);

        $this->otherEmployee = User::create([
            'auth_id' => 202,
            'name' => 'Maria Clara',
            'first_name' => 'Maria',
            'last_name' => 'Clara',
            'email' => 'maria.clara@sbsi.com',
            'role' => 'employee',
            'department' => 'Sales',
            'grade' => 'L2',
            'contact_number' => '+63 918 333 4444',
        ]);
    }

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson('/api/profile/payout-accounts')->assertStatus(401);
        $this->postJson('/api/profile/payout-accounts', [])->assertStatus(401);
        $this->patchJson('/api/profile/payout-accounts/1/default')->assertStatus(401);
        $this->deleteJson('/api/profile/payout-accounts/1')->assertStatus(401);
    }

    public function test_creates_bank_and_ewallet_accounts_storing_encrypted_number_and_last4(): void
    {
        $bankResponse = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'bank',
                'provider_name' => 'BPI',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '1234-5678-9012',
                'is_default' => true,
            ]);

        $bankResponse->assertStatus(201)
            ->assertJsonPath('data.channel_type', 'bank')
            ->assertJsonPath('data.provider_name', 'BPI')
            ->assertJsonPath('data.account_name', 'Juan Dela Cruz')
            ->assertJsonPath('data.account_last4', '9012')
            ->assertJsonPath('data.masked_account_number', '****9012')
            ->assertJsonPath('data.is_default', true)
            ->assertJsonMissingPath('data.account_number_encrypted');

        $bankId = (int) $bankResponse->json('data.id');
        $rawBank = DB::table('user_payout_accounts')->where('id', $bankId)->first();

        $this->assertNotNull($rawBank);
        $this->assertNotSame('1234-5678-9012', $rawBank->account_number_encrypted);
        $this->assertStringNotContainsString('1234-5678-9012', $rawBank->account_number_encrypted);
        $this->assertSame('9012', $rawBank->account_last4);

        $decryptedModel = UserPayoutAccount::findOrFail($bankId);
        $this->assertSame('1234-5678-9012', $decryptedModel->account_number_encrypted);

        $ewalletResponse = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'ewallet',
                'provider_name' => 'GCash',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '09171235678',
                'is_default' => false,
            ]);

        $ewalletResponse->assertStatus(201)
            ->assertJsonPath('data.channel_type', 'ewallet')
            ->assertJsonPath('data.provider_name', 'GCash')
            ->assertJsonPath('data.account_last4', '5678')
            ->assertJsonPath('data.masked_account_number', '****5678')
            ->assertJsonPath('data.is_default', false);

        $this->assertSame(2, $this->employee->payoutAccounts()->count());

        $auditLogs = DB::table('audit_logs')
            ->where('actor_id', $this->employee->id)
            ->where('action_type', 'PAYOUT_ACCOUNT_SAVED')
            ->where('entity_type', 'user_payout_account')
            ->get();

        $this->assertCount(2, $auditLogs);
        foreach ($auditLogs as $log) {
            $this->assertStringNotContainsString('1234-5678-9012', (string) $log->after_state);
            $this->assertStringNotContainsString('09171235678', (string) $log->after_state);
        }
    }

    public function test_creates_payout_account_from_client_encrypted_envelope_and_rejects_malformed_envelope(): void
    {
        $privateKeyPath = storage_path('framework/testing/payout_crypto_private.pem');
        $publicKeyPath = storage_path('framework/testing/payout_crypto_public.pem');
        @unlink($privateKeyPath);
        @unlink($publicKeyPath);

        config([
            'services.crypto.private_key_path' => $privateKeyPath,
            'services.crypto.public_key_path' => $publicKeyPath,
        ]);

        try {
            // 1. Full JSON payload encrypted in envelope
            $fullEnvelope = $this->encryptClientEnvelope(json_encode([
                'channel_type' => 'bank',
                'provider_name' => 'UnionBank',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '109456789012',
                'is_default' => true,
            ], JSON_THROW_ON_ERROR));

            $fullResponse = $this
                ->withoutMiddleware(AuthenticateWithExternalService::class)
                ->actingAs($this->employee)
                ->postJson('/api/profile/payout-accounts', $fullEnvelope);

            $fullResponse->assertStatus(201)
                ->assertJsonPath('data.provider_name', 'UnionBank')
                ->assertJsonPath('data.account_last4', '9012')
                ->assertJsonPath('data.masked_account_number', '****9012')
                ->assertJsonPath('data.is_default', true);

            // 2. Only raw account_number string encrypted in envelope alongside plain metadata fields
            $fieldEnvelope = $this->encryptClientEnvelope('09187654321');

            $fieldResponse = $this
                ->withoutMiddleware(AuthenticateWithExternalService::class)
                ->actingAs($this->employee)
                ->postJson('/api/profile/payout-accounts', array_merge([
                    'channel_type' => 'ewallet',
                    'provider_name' => 'Maya',
                    'account_name' => 'Juan Dela Cruz',
                    'is_default' => false,
                ], $fieldEnvelope));

            $fieldResponse->assertStatus(201)
                ->assertJsonPath('data.provider_name', 'Maya')
                ->assertJsonPath('data.account_last4', '4321')
                ->assertJsonPath('data.masked_account_number', '****4321');

            $mayaId = (int) $fieldResponse->json('data.id');
            $this->assertSame('09187654321', UserPayoutAccount::findOrFail($mayaId)->account_number_encrypted);

            // 3. JSON.stringify("09175554444") scalar string encrypted in envelope is cleanly unwrapped
            $jsonScalarEnvelope = $this->encryptClientEnvelope(json_encode('09175554444', JSON_THROW_ON_ERROR));

            $jsonScalarResponse = $this
                ->withoutMiddleware(AuthenticateWithExternalService::class)
                ->actingAs($this->employee)
                ->postJson('/api/profile/payout-accounts', array_merge([
                    'channel_type' => 'ewallet',
                    'provider_name' => 'GCash',
                    'account_name' => 'Juan Dela Cruz',
                    'is_default' => false,
                ], $jsonScalarEnvelope));

            $jsonScalarResponse->assertStatus(201)
                ->assertJsonPath('data.account_last4', '4444')
                ->assertJsonPath('data.masked_account_number', '****4444');

            $gcashId = (int) $jsonScalarResponse->json('data.id');
            $this->assertSame('09175554444', UserPayoutAccount::findOrFail($gcashId)->account_number_encrypted);

            // 4. Malformed ciphertext returns 422 validation error, not 500
            $badResponse = $this
                ->withoutMiddleware(AuthenticateWithExternalService::class)
                ->actingAs($this->employee)
                ->postJson('/api/profile/payout-accounts', [
                    'channel_type' => 'ewallet',
                    'provider_name' => 'Maya',
                    'account_name' => 'Juan Dela Cruz',
                    'encryptedKey' => base64_encode('invalid-key'),
                    'iv' => base64_encode(random_bytes(12)),
                    'ciphertext' => base64_encode('tampered-ciphertext-payload'),
                ]);

            $badResponse->assertStatus(422)
                ->assertJsonValidationErrors(['account_number']);
        } finally {
            @unlink($privateKeyPath);
            @unlink($publicKeyPath);
        }
    }

    public function test_rejects_plaintext_account_number_with_422_when_encrypted_envelope_is_required(): void
    {
        $privateKeyPath = storage_path('framework/testing/payout_crypto_require_private.pem');
        $publicKeyPath = storage_path('framework/testing/payout_crypto_require_public.pem');
        @unlink($privateKeyPath);
        @unlink($publicKeyPath);

        config([
            'services.crypto.require_envelope' => true,
            'services.crypto.private_key_path' => $privateKeyPath,
            'services.crypto.public_key_path' => $publicKeyPath,
        ]);

        try {
            $plaintextResponse = $this
                ->withoutMiddleware(AuthenticateWithExternalService::class)
                ->actingAs($this->employee)
                ->postJson('/api/profile/payout-accounts', [
                    'channel_type' => 'bank',
                    'provider_name' => 'BPI',
                    'account_name' => 'Juan Dela Cruz',
                    'account_number' => '1234567890',
                    'is_default' => true,
                ]);

            $plaintextResponse->assertStatus(422)
                ->assertJsonValidationErrors(['account_number']);

            $encryptedEnvelope = $this->encryptClientEnvelope(json_encode([
                'channel_type' => 'bank',
                'provider_name' => 'BPI',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '1234567890',
                'is_default' => true,
            ], JSON_THROW_ON_ERROR));

            $encryptedResponse = $this
                ->withoutMiddleware(AuthenticateWithExternalService::class)
                ->actingAs($this->employee)
                ->postJson('/api/profile/payout-accounts', $encryptedEnvelope);

            $encryptedResponse->assertStatus(201)
                ->assertJsonPath('data.account_last4', '7890');
        } finally {
            @unlink($privateKeyPath);
            @unlink($publicKeyPath);
        }
    }

    public function test_api_list_omits_raw_encrypted_number_and_returns_masked_account_number(): void
    {
        $this->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'ewallet',
                'provider_name' => 'GCash',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '09170005678',
                'is_default' => false,
            ])
            ->assertStatus(201);

        $this->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->otherEmployee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'bank',
                'provider_name' => 'BDO',
                'account_name' => 'Maria Clara',
                'account_number' => '998877665544',
                'is_default' => true,
            ])
            ->assertStatus(201);

        $response = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->getJson('/api/profile/payout-accounts');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.masked_account_number', '****5678')
            ->assertJsonPath('data.0.account_last4', '5678')
            ->assertJsonMissingPath('data.0.account_number_encrypted');
    }

    public function test_setting_second_account_as_default_clears_previous_default(): void
    {
        $first = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'bank',
                'provider_name' => 'BPI',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '111122223333',
                'is_default' => true,
            ])
            ->assertStatus(201)
            ->json('data');

        $otherDefault = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->otherEmployee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'bank',
                'provider_name' => 'BDO',
                'account_name' => 'Maria Clara',
                'account_number' => '444455556666',
                'is_default' => true,
            ])
            ->assertStatus(201)
            ->json('data');

        $second = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'ewallet',
                'provider_name' => 'GCash',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '09171119999',
                'is_default' => true,
            ])
            ->assertStatus(201)
            ->json('data');

        $this->assertFalse(UserPayoutAccount::findOrFail($first['id'])->is_default);
        $this->assertTrue(UserPayoutAccount::findOrFail($second['id'])->is_default);
        $this->assertTrue(UserPayoutAccount::findOrFail($otherDefault['id'])->is_default);

        // Switching default back to first via PATCH endpoint
        $patchResponse = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->patchJson("/api/profile/payout-accounts/{$first['id']}/default");

        $patchResponse->assertOk()
            ->assertJsonPath('data.id', $first['id'])
            ->assertJsonPath('data.is_default', true);

        $this->assertTrue(UserPayoutAccount::findOrFail($first['id'])->is_default);
        $this->assertFalse(UserPayoutAccount::findOrFail($second['id'])->is_default);

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->employee->id,
            'action_type' => 'PAYOUT_ACCOUNT_SAVED',
            'entity_type' => 'user_payout_account',
            'entity_id' => $first['id'],
        ]);
    }

    public function test_accessing_or_deleting_another_users_payout_account_returns_403_forbidden(): void
    {
        $created = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'bank',
                'provider_name' => 'BPI',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '1234567890',
                'is_default' => true,
            ])
            ->assertStatus(201)
            ->json('data');

        $deleteResponse = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->otherEmployee)
            ->deleteJson("/api/profile/payout-accounts/{$created['id']}");

        $deleteResponse->assertStatus(403);

        $defaultResponse = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->otherEmployee)
            ->patchJson("/api/profile/payout-accounts/{$created['id']}/default");

        $defaultResponse->assertStatus(403);

        $this->assertNotSoftDeleted('user_payout_accounts', ['id' => $created['id']]);
    }

    public function test_deleting_own_payout_account_writes_audit_log_and_soft_deletes(): void
    {
        $created = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'ewallet',
                'provider_name' => 'GCash',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '09178887777',
                'is_default' => false,
            ])
            ->assertStatus(201)
            ->json('data');

        $deleteResponse = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->deleteJson("/api/profile/payout-accounts/{$created['id']}");

        $deleteResponse->assertOk();

        $this->assertSoftDeleted('user_payout_accounts', ['id' => $created['id']]);

        $this->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->getJson('/api/profile/payout-accounts')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $this->employee->id,
            'action_type' => 'PAYOUT_ACCOUNT_DELETED',
            'entity_type' => 'user_payout_account',
            'entity_id' => $created['id'],
        ]);

        $deleteAudit = DB::table('audit_logs')
            ->where('actor_id', $this->employee->id)
            ->where('action_type', 'PAYOUT_ACCOUNT_DELETED')
            ->where('entity_id', $created['id'])
            ->first();

        $this->assertNotNull($deleteAudit);
        $this->assertStringContainsString('7777', (string) $deleteAudit->before_state);
        $this->assertStringNotContainsString('09178887777', (string) $deleteAudit->before_state);
    }

    public function test_validates_payout_account_fields(): void
    {
        $response = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'crypto',
                'provider_name' => '',
                'account_name' => '',
                'account_number' => '----',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['channel_type', 'provider_name', 'account_name', 'account_number']);
    }

    public function test_returns_404_for_missing_or_soft_deleted_payout_account_and_exposes_user_relation(): void
    {
        $created = $this
            ->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->postJson('/api/profile/payout-accounts', [
                'channel_type' => 'bank',
                'provider_name' => 'BDO',
                'account_name' => 'Juan Dela Cruz',
                'account_number' => '0011223344',
                'is_default' => false,
            ])
            ->assertStatus(201)
            ->json('data');

        $this->assertCount(1, $this->employee->payoutAccounts()->get());

        $this->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->deleteJson("/api/profile/payout-accounts/{$created['id']}")
            ->assertOk();

        $this->assertCount(0, $this->employee->payoutAccounts()->get());

        $this->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->patchJson("/api/profile/payout-accounts/{$created['id']}/default")
            ->assertStatus(404);

        $this->withoutMiddleware(AuthenticateWithExternalService::class)
            ->actingAs($this->employee)
            ->deleteJson('/api/profile/payout-accounts/999999')
            ->assertStatus(404);
    }

    /**
     * Build a client-side crypto envelope compatible with PayloadDecryptionService::decryptEnvelope().
     *
     * @return array{encryptedKey: string, iv: string, ciphertext: string}
     */
    private function encryptClientEnvelope(string $plaintext): array
    {
        $publicKeyPem = PayloadDecryptionService::getPublicKeyPem();
        $aesKey = random_bytes(32);
        $iv = random_bytes(12);
        $tag = '';

        $cipherRaw = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $aesKey,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        $this->assertNotFalse($cipherRaw);

        $encodedSeed = $this->oaepSha256Encode($aesKey, 256);
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        $this->assertNotFalse($publicKey);

        $encryptedKey = '';
        $ok = openssl_public_encrypt($encodedSeed, $encryptedKey, $publicKey, OPENSSL_NO_PADDING);
        $this->assertTrue($ok);

        return [
            'encryptedKey' => base64_encode($encryptedKey),
            'iv' => base64_encode($iv),
            'ciphertext' => base64_encode($cipherRaw . $tag),
        ];
    }

    private function oaepSha256Encode(string $message, int $k): string
    {
        $hLen = 32;
        $lHash = hash('sha256', '', true);
        $ps = str_repeat("\x00", $k - strlen($message) - 2 * $hLen - 2);
        $db = $lHash . $ps . "\x01" . $message;
        $seed = random_bytes($hLen);
        $dbMask = $this->mgf1Sha256($seed, $k - $hLen - 1);
        $maskedDB = $db ^ $dbMask;
        $seedMask = $this->mgf1Sha256($maskedDB, $hLen);
        $maskedSeed = $seed ^ $seedMask;

        return "\x00" . $maskedSeed . $maskedDB;
    }

    private function mgf1Sha256(string $seed, int $length): string
    {
        $t = '';
        $counter = 0;
        while (strlen($t) < $length) {
            $t .= hash('sha256', $seed . pack('N', $counter), true);
            $counter++;
        }

        return substr($t, 0, $length);
    }
}
