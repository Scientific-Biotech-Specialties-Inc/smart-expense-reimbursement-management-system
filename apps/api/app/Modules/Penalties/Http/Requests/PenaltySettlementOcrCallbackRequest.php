<?php

namespace App\Modules\Penalties\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class PenaltySettlementOcrCallbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Authenticated by auth.ai-service-api middleware
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'proof_id' => ['nullable', 'integer'],
            'settlement_id' => ['nullable', 'integer'],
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
            'invoice_number' => ['nullable', 'string', 'max:255'],
            'recipient_name' => ['nullable', 'string', 'max:255'],
            'vendor_name' => ['nullable', 'string', 'max:255'],
            'account_last4' => ['nullable', 'string', 'max:32'],
            'confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'ocr_confidence_score' => ['nullable', 'numeric', 'min:0', 'max:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $routeId = (int) $this->route('id');
            $bodyId = $this->input('settlement_id') ?? $this->input('proof_id');

            if ($bodyId !== null && (int) $bodyId !== $routeId) {
                $validator->errors()->add('proof_id', 'Callback identifier does not match the route parameter.');
            }
        });
    }
}
