<?php

namespace App\Modules\Penalties\Http\Requests;

use App\Modules\Penalties\Models\CompanyPaymentAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpsertCompanyPaymentAccountRequest extends FormRequest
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
            'channel_type' => ['required', 'string', Rule::in(CompanyPaymentAccount::ALLOWED_CHANNELS)],
            'provider_name' => ['required', 'string', 'min:2', 'max:80'],
            'account_name' => ['required', 'string', 'min:2', 'max:150'],
            'account_number' => ['required', 'string', 'min:4', 'max:100'],
            'instructions' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:999'],
        ];
    }
}
