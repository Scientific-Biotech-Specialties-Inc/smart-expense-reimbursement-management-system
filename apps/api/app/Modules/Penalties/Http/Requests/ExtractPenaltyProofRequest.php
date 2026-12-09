<?php

namespace App\Modules\Penalties\Http\Requests;

use App\Modules\Penalties\Models\CompanyPaymentAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExtractPenaltyProofRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cash_advance_id' => ['required', 'integer', 'exists:cash_advances,id'],
            'company_payment_account_id' => ['required', 'integer', 'exists:company_payment_accounts,id'],
            'payment_method' => ['nullable', 'string', Rule::in(CompanyPaymentAccount::ALLOWED_CHANNELS)],
            'amount_paid' => ['required', 'numeric', 'min:0.01'],
            'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf', 'max:2048'],
        ];
    }
}
