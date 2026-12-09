<?php

namespace App\Modules\CashAdvances\Http\Requests;

use App\Modules\Reimbursements\Models\PayoutDispute;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OpenCashAdvanceDisputeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('reason') && is_string($this->input('reason'))) {
            $merge['reason'] = trim($this->input('reason'));
        }

        if ($this->has('reason_category') && is_string($this->input('reason_category'))) {
            $merge['reason_category'] = trim($this->input('reason_category'));
        }

        if ($this->has('actual_amount_received') && $this->input('actual_amount_received') === '') {
            $merge['actual_amount_received'] = null;
        }

        if (!empty($merge)) {
            $this->merge($merge);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason_category' => ['required', 'string', Rule::in(PayoutDispute::REASON_CATEGORIES)],
            'actual_amount_received' => [
                'nullable',
                'required_if:reason_category,' . PayoutDispute::REASON_WRONG_AMOUNT,
                'numeric',
                'min:0',
            ],
            'reason' => ['nullable', 'string', 'max:2000'],
            'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf', 'max:2048'],
        ];
    }
}
