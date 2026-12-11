<?php

namespace App\Modules\CashAdvances\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DisburseCashAdvanceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true; // handled by Policy
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'channel' => 'required_without:payout_method|nullable|string|max:100|not_in:Cash,cash',
            'reference' => 'nullable|string|max:100',
            'reference_number' => 'nullable|string|max:100',
            'payout_proof_id' => 'nullable|integer|exists:payout_proofs,id',
            'proof_skipped' => 'nullable|boolean',
            'granted_by' => 'nullable|string|max:255',
            'payout_method' => 'required_without:channel|nullable|string|in:Bank Transfer,E-wallet,Card,Visa,Other',
            'payout_method_other' => 'required_if:payout_method,Other|nullable|string|max:255',
            'granter_signature' => 'required_with:payout_method|nullable|string',
            'password' => 'required_without_all:encryptedKey,iv,ciphertext|nullable|string',
            'encryptedKey' => 'nullable|string',
            'iv' => 'nullable|string',
            'ciphertext' => 'nullable|string',
        ];
    }
}
