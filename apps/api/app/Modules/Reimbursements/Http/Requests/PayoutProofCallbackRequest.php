<?php

namespace App\Modules\Reimbursements\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class PayoutProofCallbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Auth is handled by the AuthenticateAiServiceApi middleware.
    }

    public function rules(): array
    {
        return [
            'proof_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'string', 'max:50'],
            'error' => ['nullable', 'string'],
            'rejection_code' => ['nullable', 'string', 'max:50'],
            'rejection_reason' => ['nullable', 'string'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'total_amount' => ['nullable', 'numeric', 'min:0'],
            'transfer_fee' => ['nullable', 'numeric', 'min:0'],
            'transfer_date' => ['nullable', 'string', 'max:64'],
            'transaction_date' => ['nullable', 'string', 'max:64'],
            'reference_number' => ['nullable', 'string', 'max:120'],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'account_last4' => ['nullable', 'string', 'max:32'],
            'confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'ocr_confidence_score' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'redaction_boxes' => ['nullable', 'array'],
            'bounding_boxes' => ['nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $routeProofId = (int) $this->route('id');
            $bodyProofId = $this->input('proof_id');

            if ($bodyProofId !== null && (int) $bodyProofId !== $routeProofId) {
                $validator->errors()->add('proof_id', 'The callback proof_id does not match the route parameter.');
            }
        });
    }
}
