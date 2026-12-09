<?php

namespace App\Modules\Penalties\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SubmitDraftPenaltySettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('reference_number') && is_string($this->input('reference_number'))) {
            $this->merge([
                'reference_number' => trim($this->input('reference_number')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount_paid' => ['required', 'numeric', 'min:0.01'],
            'payment_date' => ['required', 'date', 'before_or_equal:today'],
            'reference_number' => ['required', 'string', 'min:3', 'max:100'],
        ];
    }
}
