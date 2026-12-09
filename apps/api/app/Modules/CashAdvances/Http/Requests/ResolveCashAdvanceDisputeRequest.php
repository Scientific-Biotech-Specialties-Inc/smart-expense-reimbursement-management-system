<?php

namespace App\Modules\CashAdvances\Http\Requests;

use App\Modules\CashAdvances\Services\CashAdvanceDisputeService;
use App\Modules\Reimbursements\Models\PayoutDispute;
use Illuminate\Foundation\Http\FormRequest;

class ResolveCashAdvanceDisputeRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $merged = [];

        if (!$this->filled('outcome') && $this->filled('status')) {
            $merged['outcome'] = trim((string) $this->input('status'));
        } elseif ($this->has('outcome') && is_string($this->input('outcome'))) {
            $merged['outcome'] = trim($this->input('outcome'));
        }

        if ($this->has('resolution_notes') && is_string($this->input('resolution_notes'))) {
            $merged['resolution_notes'] = trim($this->input('resolution_notes'));
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }

    public function authorize(): bool
    {
        return app(CashAdvanceDisputeService::class)->canManageDisputes($this->user());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'outcome' => [
                'required',
                'string',
                'in:' . implode(',', PayoutDispute::RESOLVED_STATUSES),
            ],
            'resolution_notes' => ['required', 'string', 'max:2000'],
            'difference_amount' => ['nullable', 'numeric', 'gt:0'],
            'proof' => [
                'required_if:outcome,' . PayoutDispute::STATUS_RESOLVED_REDISBURSED,
                'nullable',
                'file',
                'mimes:jpeg,jpg,png,pdf',
                'max:2048',
            ],
            'password' => ['required_without_all:encryptedKey,iv,ciphertext', 'nullable', 'string'],
            'encryptedKey' => ['nullable', 'string'],
            'iv' => ['nullable', 'string'],
            'ciphertext' => ['nullable', 'string'],
        ];
    }
}
