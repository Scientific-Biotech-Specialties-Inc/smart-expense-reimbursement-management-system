<?php

namespace App\Modules\CashAdvances\Http\Requests;

use App\Modules\Shared\Traits\ValidatesRevertRequest;
use Illuminate\Foundation\Http\FormRequest;

class RevertCashAdvanceRequest extends FormRequest
{
    use ValidatesRevertRequest;

    protected function prepareForValidation(): void
    {
        $this->prepareRevertValidation();
    }

    public function authorize(): bool
    {
        return true; // handled by CashAdvancePolicy::revert
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return self::revertValidationRules();
    }
}
