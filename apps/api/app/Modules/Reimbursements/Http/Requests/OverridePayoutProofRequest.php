<?php

namespace App\Modules\Reimbursements\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OverridePayoutProofRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('reason') && is_string($this->input('reason'))) {
            $this->merge([
                'reason' => trim($this->input('reason')),
            ]);
        }
    }

    public function authorize(): bool
    {
        return $this->user()?->can('serms.reimbursements.manage') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'proof_id' => ['nullable', 'integer', 'exists:payout_proofs,id'],
            'reason' => ['required', 'string', 'min:20', 'max:1000'],
            'password' => ['required_without_all:encryptedKey,iv,ciphertext', 'nullable', 'string'],
            'encryptedKey' => ['nullable', 'string'],
            'iv' => ['nullable', 'string'],
            'ciphertext' => ['nullable', 'string'],
        ];
    }
}
