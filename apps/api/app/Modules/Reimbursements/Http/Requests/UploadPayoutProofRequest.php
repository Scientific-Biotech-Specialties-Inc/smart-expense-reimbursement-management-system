<?php

namespace App\Modules\Reimbursements\Http\Requests;

use App\Modules\Reimbursements\Models\PayoutProof;
use Illuminate\Foundation\Http\FormRequest;

class UploadPayoutProofRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('serms.reimbursements.manage') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'proof' => ['required', 'file', 'mimes:jpeg,jpg,png,pdf', 'max:2048'],
            'proof_stage' => [
                'nullable',
                'string',
                'in:' . PayoutProof::STAGE_DISBURSEMENT,
            ],
        ];
    }
}
