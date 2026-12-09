<?php

namespace App\Modules\Penalties\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyPenaltySettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasAdminPrivileges() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'password' => ['required_without_all:encryptedKey,iv,ciphertext', 'nullable', 'string'],
            'encryptedKey' => ['nullable', 'string'],
            'iv' => ['nullable', 'string'],
            'ciphertext' => ['nullable', 'string'],
        ];
    }
}
