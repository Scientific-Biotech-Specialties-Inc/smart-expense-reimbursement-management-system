<?php

namespace App\Modules\Users\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Shared\Services\PayloadDecryptionService;
use App\Modules\Users\Http\Requests\StorePayoutAccountRequest;
use App\Modules\Users\Services\PayoutAccountService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PayoutAccountController extends Controller
{
    public function __construct(private readonly PayoutAccountService $payoutAccountService)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->payoutAccountService->listForUser($request->user()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $this->resolveAccountPayload($request);

        $validated = Validator::make(
            $payload,
            StorePayoutAccountRequest::rulesDefinition(),
            StorePayoutAccountRequest::messagesDefinition()
        )->validate();

        $account = $this->payoutAccountService->createForUser(
            $request->user(),
            $validated,
            $request->ip()
        );

        return response()->json([
            'message' => 'Payout account saved successfully.',
            'data' => $account,
        ], 201);
    }

    public function setDefault(Request $request, int $id): JsonResponse
    {
        try {
            $account = $this->payoutAccountService->setDefault($request->user(), $id, $request->ip());

            return response()->json([
                'message' => 'Default payout account updated.',
                'data' => $account,
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Payout account not found.'], 404);
        }
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $this->payoutAccountService->deleteForUser($request->user(), $id, $request->ip());

            return response()->json([
                'message' => 'Payout account deleted successfully.',
            ]);
        } catch (AuthorizationException $e) {
            return response()->json(['message' => $e->getMessage()], 403);
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'Payout account not found.'], 404);
        }
    }

    /**
     * Decrypt client-side RSA+AES-GCM envelope BEFORE validating when present,
     * falling back to plain request fields when absent.
     *
     * @return array<string, mixed>
     */
    private function resolveAccountPayload(Request $request): array
    {
        $hasEnvelope = $request->filled('encryptedKey') || $request->filled('iv') || $request->filled('ciphertext');

        if (!$hasEnvelope && (app()->environment('production') || config('services.crypto.require_envelope', false))) {
            Log::warning('PayoutAccountController@resolveAccountPayload: Client-side encrypted envelope is required.', [
                'user_id' => $request->user()?->id,
            ]);
            throw ValidationException::withMessages([
                'account_number' => ['Encrypted payout account payload is required. Please refresh and try again.'],
            ]);
        }

        if ($hasEnvelope) {
            try {
                $decrypted = PayloadDecryptionService::decryptEnvelope(
                    $request->only(['encryptedKey', 'iv', 'ciphertext'])
                );
            } catch (\Throwable $e) {
                Log::error('PayoutAccountController@resolveAccountPayload: Failed to decrypt payout account envelope.', [
                    'user_id' => $request->user()?->id,
                    'error' => $e->getMessage(),
                ]);
                throw ValidationException::withMessages([
                    'account_number' => ['Encrypted payout account payload could not be verified. Please refresh and try again.'],
                ]);
            }

            $plainMetadata = $request->only([
                'channel_type',
                'provider_name',
                'account_name',
                'is_default',
            ]);

            $decoded = json_decode($decrypted, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $payload = array_merge($plainMetadata, $decoded);
            } elseif (json_last_error() === JSON_ERROR_NONE && is_string($decoded)) {
                $payload = array_merge($plainMetadata, ['account_number' => $decoded]);
            } else {
                $payload = array_merge($plainMetadata, ['account_number' => $decrypted]);
            }
        } else {
            $payload = $request->only([
                'channel_type',
                'provider_name',
                'account_name',
                'account_number',
                'is_default',
            ]);
        }

        if (isset($payload['account_number']) && is_int($payload['account_number'])) {
            $payload['account_number'] = (string) $payload['account_number'];
        }

        return $payload;
    }
}
