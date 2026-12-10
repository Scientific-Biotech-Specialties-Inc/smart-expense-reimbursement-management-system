<?php

namespace App\Modules\Reimbursements\Jobs;

use App\Modules\Ai\Contracts\AsyncOcrEngineInterface;
use App\Modules\Ai\Exceptions\AiServiceException;
use App\Modules\Reimbursements\Models\PayoutProof;
use App\Modules\Reimbursements\Services\PayoutProofService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DispatchPayoutProofToAiService implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $proofId;

    /**
     * Exponential backoff delays (seconds) between retries.
     *
     * @return int[]
     */
    public function backoff(): array
    {
        return [30, 60, 120];
    }

    public function __construct(int|PayoutProof $proof)
    {
        $this->proofId = $proof instanceof PayoutProof ? (int) $proof->id : (int) $proof;
        // Honor AI_SERVICE_OCR_QUEUE_CONNECTION (sync by default) like receipt OCR,
        // so dispatch runs inline where no queue worker is deployed instead of
        // sitting pending on the default database queue forever.
        $this->connection = config('services.ai_service.ocr_queue_connection') ?: 'sync';
    }

    public function handle(AsyncOcrEngineInterface $ocrEngine, PayoutProofService $proofService): void
    {
        $proof = PayoutProof::findOrFail($this->proofId);

        if ($proof->content_match_status !== PayoutProof::MATCH_PENDING) {
            Log::info('DispatchPayoutProofToAiService: skipping non-pending payout proof.', [
                'proof_id' => $proof->id,
                'content_match_status' => $proof->content_match_status,
            ]);

            return;
        }

        $fileUrl = $proofService->resolveStorageUrl($proof->file_path, 30);
        $baseUrl = config('services.ai_service.callback_base_url') ?: config('app.url');
        $callbackUrl = rtrim((string) $baseUrl, '/')
            . "/api/reimbursements/payout-proofs/{$proof->id}/ocr-callback";

        try {
            $ocrEngine->sendPayoutProofForProcessing($proof->id, [$fileUrl], $callbackUrl);

            Log::info('DispatchPayoutProofToAiService: payout proof accepted by AI service.', [
                'proof_id' => $proof->id,
                'payout_id' => $proof->payout_id,
                'callback_url' => $callbackUrl,
            ]);
        } catch (AiServiceException $e) {
            Log::error('DispatchPayoutProofToAiService: AI OCR service call failed.', [
                'proof_id' => $proof->id,
                'payout_id' => $proof->payout_id,
                'callback_url' => $callbackUrl,
                'ai_service_configured' => (bool) config('services.ai_service.url'),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        } catch (\Throwable $e) {
            Log::error('DispatchPayoutProofToAiService: unexpected error dispatching payout proof OCR.', [
                'proof_id' => $proof->id,
                'payout_id' => $proof->payout_id,
                'callback_url' => $callbackUrl,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('DispatchPayoutProofToAiService: all retries exhausted for payout proof.', [
            'proof_id' => $this->proofId,
            'error' => $exception->getMessage(),
        ]);

        app(PayoutProofService::class)->markVerificationError($this->proofId, $exception->getMessage());
    }
}
