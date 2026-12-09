<?php

namespace App\Modules\Penalties\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class PenaltyHoldException extends RuntimeException
{
    public function __construct(
        string $message = 'Your account is on a penalty hold due to active unsigned payout strike(s). Sign your overdue payout(s) to automatically clear each strike and lift the hold.',
        public readonly int $activeStrikesCount = 1,
        public readonly string $errorCode = 'PENALTY_HOLD_ACTIVE',
        public readonly float $unpaidPenaltyTotal = 0.0,
    ) {
        parent::__construct($message, 403);
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
            'active_strikes_count' => $this->activeStrikesCount,
            'unpaid_penalty_total' => round($this->unpaidPenaltyTotal, 2),
        ], 403);
    }
}
