<?php

namespace App\Jobs;

use App\Models\Invoice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

class DispatchInvoiceAuditJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public array $backoff = [10, 30, 60];

    public function __construct(public Invoice $invoice)
    {
    }

    public function handle(): void
    {
        $baseUrl = rtrim((string) config('services.ai_engine.url'), '/');
        $secret = (string) config('services.ai_engine.hmac_secret');
        $diskName = (string) config('filesystems.invoices_disk', 'local');
        $driver = (string) config("filesystems.disks.{$diskName}.driver", 'local');

        $payload = [
            'invoice_id'   => $this->invoice->id,
            'callback_url' => url('/api/webhooks/audit-completed'),
        ];

        if ($driver === 's3') {
            $ttlMinutes = max(1, (int) config('filesystems.presigned_ttl_minutes', 15));
            $payload['file_url'] = Storage::disk($diskName)->temporaryUrl(
                $this->invoice->file_path,
                now()->addMinutes($ttlMinutes),
            );
        } else {
            $payload['file_path'] = Storage::disk($diskName)->path($this->invoice->file_path);
        }

        $rawBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $rawBody, $secret);

        $connectTimeout = (int) config('services.ai_engine.connect_timeout', 3);
        $timeout = (int) config('services.ai_engine.timeout', 5);
        $retryTimes = max(1, (int) config('services.ai_engine.retry_times', 2));
        $retrySleepMs = max(0, (int) config('services.ai_engine.retry_sleep_ms', 500));

        Http::connectTimeout($connectTimeout)
            ->timeout($timeout)
            ->retry(
                $retryTimes,
                $retrySleepMs,
                fn (Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                throw: true,
            )
            ->withHeaders([
                'X-Signature'       => $signature,
                'X-Idempotency-Key' => $this->invoice->idempotency_key,
                'Accept'            => 'application/json',
            ])
            ->withBody($rawBody, 'application/json')
            ->post("{$baseUrl}/v1/audits/process")
            ->throw();
    }
}
