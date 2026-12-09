<?php

namespace App\Modules\Penalties\Models;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyPaymentAccount extends Model
{
    public const CHANNEL_MAYA = 'maya';
    public const CHANNEL_GCASH = 'gcash';
    public const CHANNEL_BANK_TRANSFER = 'bank_transfer';

    public const ALLOWED_CHANNELS = [
        self::CHANNEL_MAYA,
        self::CHANNEL_GCASH,
        self::CHANNEL_BANK_TRANSFER,
    ];

    protected $table = 'company_payment_accounts';

    protected $fillable = [
        'channel_type',
        'provider_name',
        'account_name',
        'account_number',
        'instructions',
        'is_active',
        'sort_order',
        'updated_by',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
        'updated_by' => 'integer',
    ];

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
