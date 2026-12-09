<?php

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Contracts\AsyncOcrEngineInterface;
use App\Modules\Ai\Exceptions\AiServiceException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AiServiceOcrEngine implements AsyncOcrEngineInterface
{
    /**
     * POST a receipt dispatch request to the external AI OCR + categorization service.
     *
     * The AI service is responsible for:
     *   1. Downloading the file from the provided file_url (Supabase).
     *   2. Running OCR and expense categorization asynchronously.
     *   3. POSTing results back to the callback_url when complete.
     *
     * @param  int    $receiptId   SERMS receipt ID — echoed back in the AI callback.
     * @param  array  $fileUrls    Array of Supabase public URLs of the uploaded receipt files.
     * @param  string $callbackUrl SERMS callback endpoint for OCR results.
     * @return void
     *
     * @throws AiServiceException on HTTP error or connectivity failure.
     */
    public function sendForProcessing(int $receiptId, array $fileUrls, string $callbackUrl): void
    {
        $this->postToOcrEndpoint(
            payload: [
                'receipt_id' => $receiptId,
                'file_urls' => $fileUrls,
                'callback_url' => $callbackUrl,
                'prompt_instruction' => 'These images are multiple pages of a single receipt. Please analyze them together and extract the total data as one receipt.',
            ],
            subjectLabel: 'receipt',
            logContext: [
                'receipt_id' => $receiptId,
                'file_urls' => $fileUrls,
                'callback_url' => $callbackUrl,
            ],
            on422: function (array $data) use ($receiptId): void {
                Log::warning('AiServiceOcrEngine: quality rejection 422 returned from AI service.', [
                    'receipt_id' => $receiptId,
                    'response' => $data,
                ]);
                try {
                    $rejectionCode = !empty($data['rejection_code']) ? $data['rejection_code'] : 'unreadable';
                    $rejectionReason = $data['rejection_reason'] ?? $data['message'] ?? \App\Modules\Reimbursements\Models\Receipt::DEFAULT_UNREADABLE_REASON;
                    app(\App\Modules\Reimbursements\Services\OcrCallbackService::class)->handle($receiptId, [
                        'status' => 'rejected',
                        'rejection_code' => $rejectionCode,
                        'rejection_reason' => $rejectionReason,
                        'error' => $data['message'] ?? $rejectionReason,
                    ]);
                } catch (\Throwable $e) {
                    Log::error('AiServiceOcrEngine: failed to apply 422 rejection to receipt: ' . $e->getMessage());
                }
            }
        );
    }

    /**
     * POST a payout proof dispatch request (`mode: 'payout_proof'`) to the external AI OCR service.
     *
     * @throws AiServiceException on HTTP error or connectivity failure.
     */
    public function sendPayoutProofForProcessing(int $proofId, array $fileUrls, string $callbackUrl): void
    {
        $this->postToOcrEndpoint(
            payload: [
                'receipt_id' => $proofId,
                'proof_id' => $proofId,
                'mode' => 'payout_proof',
                'file_urls' => $fileUrls,
                'callback_url' => $callbackUrl,
                'prompt_instruction' => 'Extract payout proof fields (amount, transfer_fee, transfer_date, reference_number, recipient_name, account_last4, confidence) and bounding boxes for source_account/source_balance redaction.',
            ],
            subjectLabel: 'payout proof',
            logContext: [
                'proof_id' => $proofId,
                'file_urls' => $fileUrls,
                'callback_url' => $callbackUrl,
            ]
        );
    }

    /**
     * Shared HTTP client dispatch + boundary error handling for /api/ocr/process.
     *
     * @param  array<string, mixed>      $payload
     * @param  array<string, mixed>      $logContext
     * @param  (callable(array): void)|null $on422
     * @throws AiServiceException on HTTP or connectivity failure.
     */
    private function postToOcrEndpoint(
        array $payload,
        string $subjectLabel,
        array $logContext,
        ?callable $on422 = null
    ): void {
        $serviceUrl = rtrim((string) config('services.ai_service.url'), '/');
        $apiKey = (string) config('services.ai_service.api_key');
        $timeout = (int) config('services.ai_service.timeout', 10);

        Log::info("AiServiceOcrEngine: dispatching {$subjectLabel} to AI service.", $logContext);

        try {
            $response = Http::withToken($apiKey)
                ->timeout($timeout)
                ->post("{$serviceUrl}/api/ocr/process", $payload);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            throw new AiServiceException(
                "AI service unreachable: {$e->getMessage()}",
                0,
                $e
            );
        }

        if ($response->failed()) {
            if ($response->status() === 422 && $on422 !== null) {
                $on422($response->json() ?? []);
                return;
            }

            throw new AiServiceException(
                "AI service responded with HTTP {$response->status()}: {$response->body()}"
            );
        }

        Log::info("AiServiceOcrEngine: AI service accepted {$subjectLabel} for processing.", array_merge($logContext, [
            'http_status' => $response->status(),
        ]));
    }

    /**
     * Purge the stored vector embedding for a receipt from the AI service.
     */
    public function deleteReceiptEmbedding(int $receiptId): void
    {
        $serviceUrl = rtrim((string) config('services.ai_service.url'), '/');
        $apiKey     = (string) config('services.ai_service.api_key');
        $timeout    = (int) config('services.ai_service.timeout', 5);

        if (!$serviceUrl || !$apiKey) {
            return;
        }

        try {
            $response = Http::withToken($apiKey)
                ->timeout($timeout)
                ->delete("{$serviceUrl}/api/duplicate/embeddings/{$receiptId}");

            Log::info('AiServiceOcrEngine: purge embedding request sent to AI service.', [
                'receipt_id'  => $receiptId,
                'http_status' => $response->status(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('AiServiceOcrEngine: failed to purge embedding for receipt from AI service.', [
                'receipt_id' => $receiptId,
                'error'      => $e->getMessage(),
            ]);
        }
    }
}
