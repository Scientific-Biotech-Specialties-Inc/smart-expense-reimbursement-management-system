<?php

namespace App\Modules\Shared\Traits;

/**
 * Shared validation normalization and rules for admin revert-to-pending FormRequests.
 */
trait ValidatesRevertRequest
{
    /**
     * Trim incoming revert reason so whitespace-only strings fail min-length validation.
     */
    protected function prepareRevertValidation(): void
    {
        if ($this->has('reason') && is_string($this->input('reason'))) {
            $this->merge([
                'reason' => trim($this->input('reason')),
            ]);
        }
    }

    /**
     * Standard validation rules for revert reason and client-encrypted or plaintext password.
     *
     * @return array<string, string>
     */
    protected static function revertValidationRules(): array
    {
        return [
            'reason' => 'required|string|min:10|max:255',
            'password' => 'required_without_all:encryptedKey,iv,ciphertext|nullable|string',
            'encryptedKey' => 'nullable|string',
            'iv' => 'nullable|string',
            'ciphertext' => 'nullable|string',
        ];
    }
}
