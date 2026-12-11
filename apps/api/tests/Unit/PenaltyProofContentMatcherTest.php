<?php

namespace Tests\Unit;

use App\Modules\Penalties\Models\PenaltySettlement;
use App\Modules\Penalties\Services\PenaltyProofContentMatcher;
use Tests\TestCase;

class PenaltyProofContentMatcherTest extends TestCase
{
    private PenaltyProofContentMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new PenaltyProofContentMatcher();
    }

    private function makeSettlement(): PenaltySettlement
    {
        return new PenaltySettlement([
            'amount_paid' => 100.00,
            'payment_date' => '2026-12-09',
            'reference_number' => 'GCASH-778899',
            'recipient_account_name' => 'Science Biotech Specialties Inc.',
            'recipient_account_number' => '09171234567',
        ]);
    }

    private function extracted(array $overrides = []): array
    {
        return array_merge([
            'amount' => 100.00,
            'transfer_date' => '2026-12-09',
            'reference_number' => 'GCASH-778899',
            'recipient_name' => 'Science Biotech Specialties Inc.',
            'account_last4' => '4567',
            'confidence' => 0.95,
        ], $overrides);
    }

    public function test_recipient_name_mismatch_is_ignored_when_last4_matches(): void
    {
        $result = $this->matcher->match(
            $this->extracted(['recipient_name' => 'Some Other Name']),
            $this->makeSettlement()
        );

        $this->assertSame(PenaltySettlement::MATCH_MATCHED, $result['status']);
        $this->assertSame([], $result['flags']);
    }

    public function test_missing_recipient_name_is_ignored_when_last4_matches(): void
    {
        $result = $this->matcher->match(
            $this->extracted(['recipient_name' => null]),
            $this->makeSettlement()
        );

        $this->assertSame(PenaltySettlement::MATCH_MATCHED, $result['status']);
        $this->assertSame([], $result['flags']);
    }

    public function test_matching_name_no_longer_rescues_missing_last4(): void
    {
        $result = $this->matcher->match(
            $this->extracted(['account_last4' => null]),
            $this->makeSettlement()
        );

        $this->assertSame(PenaltySettlement::MATCH_FLAGGED, $result['status']);
        $this->assertNotEmpty($result['flags']);
    }

    public function test_last4_mismatch_still_flags_even_when_name_matches(): void
    {
        $result = $this->matcher->match(
            $this->extracted(['account_last4' => '9999']),
            $this->makeSettlement()
        );

        $this->assertSame(PenaltySettlement::MATCH_FLAGGED, $result['status']);
        $this->assertNotEmpty($result['flags']);
    }
}
