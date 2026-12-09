<?php

namespace App\Modules\Shared\Services;

use App\Modules\Users\Models\User;
use App\Modules\Users\Models\UserPayoutAccount;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Shared payout method, destination account encryption, and profile-default snapshot resolver
 * for Reimbursements and Cash Advances.
 */
class PayoutPreferenceResolver
{
    public const ALLOWED_METHODS = [
        'Bank Transfer',
        'E-wallet',
        'Card',
        'Visa',
        'Other',
    ];

    public const METHOD_TO_CHANNEL = [
        'Bank Transfer' => 'bank',
        'E-wallet' => 'ewallet',
    ];

    public const CHANNEL_TO_METHOD = [
        'bank' => 'Bank Transfer',
        'ewallet' => 'E-wallet',
    ];

    /**
     * Decrypt client-side encrypted payout account number envelope into `payout_account_number`.
     */
    public static function decryptAccountNumberEnvelope(Request $request): void
    {
        $encryptedKey = $request->input('payout_account_encrypted_key');
        $iv = $request->input('payout_account_iv');
        $ciphertext = $request->input('payout_account_ciphertext');

        if ($encryptedKey || $iv || $ciphertext) {
            if (! $encryptedKey || ! $iv || ! $ciphertext) {
                throw ValidationException::withMessages([
                    'payout_account_number' => ['Invalid encrypted payout account payload. Missing envelope fields.'],
                ]);
            }

            try {
                $decrypted = trim(PayloadDecryptionService::decryptEnvelope([
                    'encryptedKey' => (string) $encryptedKey,
                    'iv' => (string) $iv,
                    'ciphertext' => (string) $ciphertext,
                ]));
                $request->merge(['payout_account_number' => $decrypted]);
            } catch (\Throwable $e) {
                Log::warning('Payout account envelope decryption failed.', [
                    'error' => $e->getMessage(),
                ]);
                throw ValidationException::withMessages([
                    'payout_account_number' => ['Unable to decrypt payout account number. Please refresh the page and try again.'],
                ]);
            }

            return;
        }

        if ($request->filled('payout_account_number')
            && (app()->environment('production') || config('services.crypto.require_envelope', false))
        ) {
            throw ValidationException::withMessages([
                'payout_account_number' => ['Encrypted payout account envelope is required.'],
            ]);
        }
    }

    /**
     * Shared validation rules for submission/update endpoints (Cash disallowed).
     *
     * @return array<string, array<int, mixed>|string>
     */
    public static function submissionRules(): array
    {
        return [
            'use_profile_default' => ['nullable', 'boolean'],
            'payout_method' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    $normalized = strtolower(trim((string) $value));
                    if ($normalized === 'cash') {
                        $fail('Cash payout method is not supported because a reference is required.');
                        return;
                    }
                    if (! in_array((string) $value, self::ALLOWED_METHODS, true)) {
                        $fail('The selected payout method is invalid.');
                    }
                },
            ],
            'payout_method_other' => ['required_if:payout_method,Other', 'nullable', 'string', 'max:255'],
            'payout_account_id' => ['nullable', 'integer', 'min:1'],
            'payout_channel_type' => ['nullable', 'string', Rule::in(['bank', 'ewallet'])],
            'payout_provider' => ['nullable', 'string', 'max:80'],
            'payout_account_number' => [
                'nullable',
                'string',
                'min:4',
                'max:60',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === null || $value === '') {
                        return;
                    }
                    $alnum = preg_replace('/[^A-Za-z0-9]/', '', (string) $value) ?? '';
                    if (strlen($alnum) < 4) {
                        $fail('Account number must contain at least 4 alphanumeric characters.');
                    }
                },
            ],
        ];
    }

    /**
     * Validate ownership / profile default and return immutable destination snapshot fields.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function resolve(User $user, array $data, ?object $existingRecord = null): array
    {
        $hasUseDefault = array_key_exists('use_profile_default', $data);
        $hasMethod = array_key_exists('payout_method', $data);
        $hasAccountId = array_key_exists('payout_account_id', $data);
        $hasChannelType = array_key_exists('payout_channel_type', $data);
        $hasProvider = array_key_exists('payout_provider', $data);
        $hasAccountNumber = array_key_exists('payout_account_number', $data);

        if (! $hasUseDefault && ! $hasMethod && ! $hasAccountId && ! $hasChannelType && ! $hasProvider && ! $hasAccountNumber) {
            return [];
        }

        $useDefault = filter_var($data['use_profile_default'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($useDefault) {
            $defaultAccount = UserPayoutAccount::where('user_id', $user->id)
                ->where('is_default', true)
                ->first();

            if (! $defaultAccount) {
                throw ValidationException::withMessages([
                    'use_profile_default' => [
                        'No default payout account is set in your profile. Please add a default account in Profile or choose a payout method.',
                    ],
                ]);
            }

            $mappedMethod = self::CHANNEL_TO_METHOD[(string) $defaultAccount->channel_type] ?? 'Bank Transfer';
            $plainAccountNumber = self::nonEmptyString($defaultAccount->account_number_encrypted);

            return [
                'use_profile_default' => true,
                'payout_account_id' => (int) $defaultAccount->id,
                'payout_channel_type' => (string) $defaultAccount->channel_type,
                'payout_method' => $mappedMethod,
                'payout_method_other' => null,
                'payout_provider' => (string) $defaultAccount->provider_name,
                'payout_account_name' => (string) $defaultAccount->account_name,
                'payout_account_last4' => (string) $defaultAccount->account_last4,
                'payout_account_number_encrypted' => $plainAccountNumber,
            ];
        }

        $method = self::nonEmptyString($data['payout_method'] ?? null);
        $methodOther = self::nonEmptyString($data['payout_method_other'] ?? null);
        $accountId = $data['payout_account_id'] ?? null;
        $channelType = isset($data['payout_channel_type']) && trim((string) $data['payout_channel_type']) !== ''
            ? strtolower(trim((string) $data['payout_channel_type']))
            : null;
        $provider = self::nonEmptyString($data['payout_provider'] ?? null);
        $manualAccountNumber = self::nonEmptyString($data['payout_account_number'] ?? null);

        if ($channelType === 'cash' || ($method !== null && strtolower($method) === 'cash')) {
            throw ValidationException::withMessages([
                'payout_method' => ['Cash payout method is not supported because a reference is required.'],
            ]);
        }

        if ($method !== null) {
            if (! in_array($method, self::ALLOWED_METHODS, true)) {
                throw ValidationException::withMessages([
                    'payout_method' => ['The selected payout method is invalid.'],
                ]);
            }

            if ($method === 'Other' && $methodOther === null) {
                throw ValidationException::withMessages([
                    'payout_method_other' => ['Please specify the payout method when selecting Other.'],
                ]);
            }

            $mappedChannel = self::METHOD_TO_CHANNEL[$method] ?? null;

            if ($mappedChannel !== null && ! empty($accountId)) {
                $account = self::findOwnedAccount($user, (int) $accountId, $mappedChannel);
                $plainAccountNumber = self::nonEmptyString($account->account_number_encrypted);

                return [
                    'use_profile_default' => false,
                    'payout_account_id' => (int) $account->id,
                    'payout_channel_type' => (string) $account->channel_type,
                    'payout_method' => $method,
                    'payout_method_other' => null,
                    'payout_provider' => (string) $account->provider_name,
                    'payout_account_name' => (string) $account->account_name,
                    'payout_account_last4' => (string) $account->account_last4,
                    'payout_account_number_encrypted' => $plainAccountNumber,
                ];
            }

            // Manual method entry (Bank Transfer / E-wallet without saved profile account, or Card / Visa / Other).
            // Allow keeping existing encrypted manual account on self-edit when the user didn't re-enter a new one.
            $existingManualNumber = null;
            $existingLast4 = null;
            if ($manualAccountNumber === null
                && $existingRecord !== null
                && empty($existingRecord->payout_account_id)
                && ! ($existingRecord->use_profile_default ?? false)
                && (string) ($existingRecord->payout_method ?? '') === $method
            ) {
                $existingManualNumber = self::nonEmptyString($existingRecord->payout_account_number_encrypted ?? null);
                $existingLast4 = self::nonEmptyString($existingRecord->payout_account_last4 ?? null);
            }

            $effectiveAccountNumber = $manualAccountNumber ?? $existingManualNumber;
            if ($effectiveAccountNumber === null) {
                throw ValidationException::withMessages([
                    'payout_account_number' => [
                        'Please enter an account number where Finance can send the grant, or choose Use Profile Default.',
                    ],
                ]);
            }

            return [
                'use_profile_default' => false,
                'payout_account_id' => null,
                'payout_channel_type' => $mappedChannel,
                'payout_method' => $method,
                'payout_method_other' => $method === 'Other' ? $methodOther : null,
                'payout_provider' => $provider,
                'payout_account_name' => null,
                'payout_account_last4' => $manualAccountNumber !== null
                    ? self::extractLast4($manualAccountNumber)
                    : ($existingLast4 ?? self::extractLast4($effectiveAccountNumber)),
                'payout_account_number_encrypted' => $effectiveAccountNumber,
            ];
        }

        // Legacy/API-direct path: payout_account_id or payout_channel_type without payout_method
        if (! empty($accountId)) {
            $account = self::findOwnedAccount($user, (int) $accountId, $channelType);
            $plainAccountNumber = self::nonEmptyString($account->account_number_encrypted);

            return [
                'use_profile_default' => false,
                'payout_account_id' => (int) $account->id,
                'payout_channel_type' => (string) $account->channel_type,
                'payout_method' => self::CHANNEL_TO_METHOD[(string) $account->channel_type] ?? null,
                'payout_method_other' => null,
                'payout_provider' => (string) $account->provider_name,
                'payout_account_name' => (string) $account->account_name,
                'payout_account_last4' => (string) $account->account_last4,
                'payout_account_number_encrypted' => $plainAccountNumber,
            ];
        }

        return [
            'use_profile_default' => false,
            'payout_account_id' => null,
            'payout_channel_type' => $channelType,
            'payout_method' => $channelType ? (self::CHANNEL_TO_METHOD[$channelType] ?? null) : null,
            'payout_method_other' => null,
            'payout_provider' => $provider,
            'payout_account_name' => null,
            'payout_account_last4' => $manualAccountNumber !== null ? self::extractLast4($manualAccountNumber) : null,
            'payout_account_number_encrypted' => $manualAccountNumber,
        ];
    }

    /**
     * Resolve the full decrypted destination account number for authorized Finance views.
     */
    public static function resolveFinanceAccountNumber(object $record): ?string
    {
        $direct = self::nonEmptyString($record->payout_account_number_encrypted ?? null);
        if ($direct !== null) {
            return $direct;
        }

        return self::nonEmptyString($record->payoutAccount?->account_number_encrypted ?? null);
    }

    public static function extractLast4(string $accountNumber): string
    {
        $digits = preg_replace('/\D+/', '', $accountNumber) ?? '';
        if (strlen($digits) >= 4) {
            return substr($digits, -4);
        }

        $alnum = preg_replace('/[^A-Za-z0-9]/', '', $accountNumber) ?? '';

        return strtoupper(substr($alnum, -4));
    }

    private static function nonEmptyString(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    private static function findOwnedAccount(User $user, int $accountId, ?string $expectedChannel = null): UserPayoutAccount
    {
        $account = UserPayoutAccount::find($accountId);
        if (! $account) {
            throw ValidationException::withMessages([
                'payout_account_id' => ['Selected payout account does not exist or is no longer active.'],
            ]);
        }

        if ((int) $account->user_id !== (int) $user->id) {
            throw new AuthorizationException('Forbidden. You do not own the selected payout account.');
        }

        if (! empty($expectedChannel) && $expectedChannel !== $account->channel_type) {
            throw ValidationException::withMessages([
                'payout_channel_type' => ['Selected payout channel type does not match the chosen payout account.'],
            ]);
        }

        return $account;
    }
}
