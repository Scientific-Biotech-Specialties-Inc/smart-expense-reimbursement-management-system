<?php

namespace App\Modules\Liquidations\Http\Requests;

use App\Modules\Shared\Traits\ValidatesRevertRequest;
use Illuminate\Foundation\Http\FormRequest;

class RevertLiquidationRequest extends FormRequest
{
    use ValidatesRevertRequest;

    protected function prepareForValidation(): void
    {
        $this->prepareRevertValidation();
    }

    public function authorize(): bool
    {
        return true; // handled in controller with explicit 403 response
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return self::revertValidationRules();
    }
}
