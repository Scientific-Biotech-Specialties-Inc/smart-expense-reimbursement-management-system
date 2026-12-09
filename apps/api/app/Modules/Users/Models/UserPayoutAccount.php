<?php

namespace App\Modules\Users\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class UserPayoutAccount extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $table = 'user_payout_accounts';

    protected $fillable = [
        'user_id',
        'channel_type',
        'provider_name',
        'account_name',
        'account_number_encrypted',
        'account_last4',
        'is_default',
    ];

    protected $hidden = [
        'account_number_encrypted',
    ];

    protected $appends = [
        'masked_account_number',
    ];

    protected $casts = [
        'account_number_encrypted' => 'encrypted',
        'is_default' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function getMaskedAccountNumberAttribute(): string
    {
        return '****' . ($this->account_last4 ?? '');
    }
}
