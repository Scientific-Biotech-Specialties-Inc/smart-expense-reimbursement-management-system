<?php

namespace App\Modules\Reimbursements\Http\Requests;

use App\Modules\Shared\Traits\ValidatesRevertRequest;
use Illuminate\Foundation\Http\FormRequest;

class RevertReimbursementRequest extends FormRequest
{
    use ValidatesRevertRequest;

    protected function prepareForValidation(): void
    {
        $this->prepareRevertValidation();
    }

    public function authorize(): bool
    {
        return $this->user()?->can('serms.reimbursements.manage') ?? false;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return self::revertValidationRules();
    }
}
