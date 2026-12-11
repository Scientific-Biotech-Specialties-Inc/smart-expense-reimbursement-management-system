<?php

namespace App\Modules\Reimbursements\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class GrantReimbursementRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'password' => 'nullable|string',
            'encryptedKey' => 'nullable|string',
            'iv' => 'nullable|string',
            'ciphertext' => 'nullable|string',
            'approved_by' => 'nullable|string|max:255',
            'granted_by' => 'nullable|string|max:255',
            'payout_method' => 'required|string|in:Bank Transfer,E-wallet,Card,Visa,Other,Penalty Offset',
            'payout_method_other' => 'required_if:payout_method,Other|nullable|string|max:255',
            'reference_number' => $this->boolean('proof_skipped')
                ? 'nullable|string|max:120'
                : 'required_if:payout_method,Card,Visa,Other|nullable|string|max:120',
            'payout_proof_id' => 'nullable|integer|exists:payout_proofs,id',
            'proof_skipped' => 'nullable|boolean',
            'granter_signature' => 'required|string',
        ];
    }
}
