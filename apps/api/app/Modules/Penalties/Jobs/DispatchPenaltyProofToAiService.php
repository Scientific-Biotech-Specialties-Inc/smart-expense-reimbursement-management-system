<?php

namespace App\Modules\Penalties\Jobs;

use App\Modules\Ai\Contracts\AsyncOcrEngineInterface;
use App\Modules\Ai\Exceptions\AiServiceException;
use App\Modules\Penalties\Models\PenaltySettlement;
use App\Modules\Penalties\Services\PenaltySettlementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DispatchPenaltyProofToAiService implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $settlementId;

    /**
     * @return int[]
     */
    public function backoff(): array
    {
        return [30, 60, 120];
    }

    public function __construct(int|PenaltySettlement $settlement)
    {
        $this->settlementId = $settlement instanceof PenaltySettlement ? (int) $settlement->id : (int) $settlement;
        // Honor AI_SERVICE_OCR_QUEUE_CONNECTION (sync by default) like receipt OCR,
        // so dispatch runs inline where no queue worker is deployed instead of
        // sitting pending on the default database queue forever.
        $this->connection = config('services.ai_service.ocr_queue_connection') ?: 'sync';
    }

    public function handle(AsyncOcrEngineInterface $ocrEngine, PenaltySettlementService $settlementService): void
    {
        $settlement = PenaltySettlement::findOrFail($this->settlementId);

        if ($settlement->content_match_status !== PenaltySettlement::MATCH_PENDING) {
            Log::info('DispatchPenaltyProofToAiService: skipping non-pending settlement proof.', [
                'settlement_id' => $settlement->id,
                'content_match_status' => $settlement->content_match_status,
            ]);

            return;
        }

        $fileUrl = $settlementService->resolveProofUrl($settlement->proof_file_path, 30);
        $baseUrl = config('services.ai_service.callback_base_url') ?: config('app.url');
        $callbackUrl = rtrim((string) $baseUrl, '/')
            . "/api/penalties/settlement-proofs/{$settlement->id}/ocr-callback";

        try {
            $ocrEngine->sendPayoutProofForProcessing($settlement->id, [$fileUrl], $callbackUrl);

            Log::info('DispatchPenaltyProofToAiService: penalty proof accepted by AI service.', [
                'settlement_id' => $settlement->id,
                'callback_url' => $callbackUrl,
            ]);
        } catch (AiServiceException $e) {
            Log::error('DispatchPenaltyProofToAiService: AI OCR service call failed.', [
                'settlement_id' => $settlement->id,
                'callback_url' => $callbackUrl,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } catch (\Throwable $e) {
            Log::error('DispatchPenaltyProofToAiService: unexpected error dispatching penalty proof OCR.', [
                'settlement_id' => $settlement->id,
                'callback_url' => $callbackUrl,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('DispatchPenaltyProofToAiService: all retries exhausted for penalty settlement proof.', [
            'settlement_id' => $this->settlementId,
            'error' => $exception->getMessage(),
        ]);

        app(PenaltySettlementService::class)->markVerificationError($this->settlementId, $exception->getMessage());
    }
}
