<?php

namespace App\Modules\Users\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePayoutAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Canonical validation rules reused by PayoutAccountController::store()
     * after decrypting any client-side crypto envelope.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rulesDefinition(): array
    {
        return [
            'channel_type' => ['required', 'string', 'in:bank,ewallet'],
            'provider_name' => ['required', 'string', 'max:80'],
            'account_name' => ['required', 'string', 'max:150'],
            'account_number' => [
                'required',
                'string',
                'min:4',
                'max:60',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $alnum = preg_replace('/[^A-Za-z0-9]/', '', (string) $value);
                    if (strlen($alnum) < 4) {
                        $fail('The account number must contain at least 4 alphanumeric characters.');
                    }
                },
            ],
            'is_default' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messagesDefinition(): array
    {
        return [
            'channel_type.required' => 'Channel type is required.',
            'channel_type.in' => 'Channel type must be either bank or ewallet.',
            'provider_name.required' => 'Provider name is required.',
            'account_name.required' => 'Account name is required.',
            'account_number.required' => 'Account number is required.',
            'account_number.min' => 'Account number must be at least 4 characters.',
        ];
    }

    public function rules(): array
    {
        return self::rulesDefinition();
    }

    public function messages(): array
    {
        return self::messagesDefinition();
    }
}
