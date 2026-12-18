<?php

namespace Tests\Feature;

use App\Jobs\DispatchInvoiceAuditJob;
use App\Models\Invoice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InvoiceUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploads_pdf_creates_invoice_and_dispatches_audit_job(): void
    {
        Storage::fake('local');
        Queue::fake();

        $pdf = UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\n%LedgerGuard test invoice\n%%EOF");

        $response = $this->postJson('/api/invoices', ['file' => $pdf]);

        $response->assertStatus(202)
            ->assertJsonPath('status', 'processing')
            ->assertJsonStructure(['id', 'file_path', 'status', 'idempotency_key']);

        $invoice = Invoice::firstOrFail();
        Storage::disk('local')->assertExists($invoice->file_path);

        Queue::assertPushed(DispatchInvoiceAuditJob::class, fn ($job) => $job->invoice->id === $invoice->id);
    }

    public function test_rejects_non_pdf_uploads_with_422(): void
    {
        Storage::fake('local');
        Queue::fake();

        $txt = UploadedFile::fake()->create('notes.txt', 10, 'text/plain');

        $this->postJson('/api/invoices', ['file' => $txt])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $this->assertDatabaseCount('invoices', 0);
        Queue::assertNothingPushed();
    }

    public function test_dispatch_job_sends_valid_hmac_sha256_signature_and_idempotency_key(): void
    {
        Storage::fake('local');
        config([
            'services.ai_engine.url'         => 'http://ai-engine.test',
            'services.ai_engine.hmac_secret' => 'super-secret-hmac-key',
        ]);

        Http::fake([
            'http://ai-engine.test/v1/audits/process' => Http::response(['accepted' => true], 202),
        ]);

        $invoice = Invoice::create([
            'file_path'       => 'invoices/test-doc.pdf',
            'status'          => 'processing',
            'idempotency_key' => 'uuid-idem-check-001',
        ]);

        (new DispatchInvoiceAuditJob($invoice))->handle();

        Http::assertSent(function (HttpClientRequest $request) use ($invoice) {
            $rawBody = $request->body();
            $expectedSignature = hash_hmac('sha256', $rawBody, 'super-secret-hmac-key');
            $decoded = json_decode($rawBody, true);

            return $request->url() === 'http://ai-engine.test/v1/audits/process'
                && $request->hasHeader('X-Signature', $expectedSignature)
                && $request->hasHeader('X-Idempotency-Key', $invoice->idempotency_key)
                && ($decoded['invoice_id'] ?? null) === $invoice->id
                && isset($decoded['file_path'])
                && ! isset($decoded['file_url']);
        });
    }

    public function test_dispatch_job_sends_presigned_s3_url_and_retries_transient_502(): void
    {
        Storage::fake('s3');
        config([
            'filesystems.invoices_disk'         => 's3',
            'filesystems.disks.s3.driver'       => 's3',
            'filesystems.presigned_ttl_minutes' => 15,
            'services.ai_engine.url'            => 'http://ai-engine.test',
            'services.ai_engine.hmac_secret'    => 'super-secret-hmac-key',
            'services.ai_engine.retry_times'    => 2,
            'services.ai_engine.retry_sleep_ms' => 10,
        ]);

        Storage::disk('s3')->put('invoices/cloud-doc.pdf', "%PDF-1.4\n%Cloud Invoice\n%%EOF");

        Http::fakeSequence()
            ->push(['detail' => 'Bad Gateway'], 502)
            ->push(['accepted' => true], 202);

        $invoice = Invoice::create([
            'file_path'       => 'invoices/cloud-doc.pdf',
            'status'          => 'processing',
            'idempotency_key' => 'uuid-s3-presigned-001',
        ]);

        (new DispatchInvoiceAuditJob($invoice))->handle();

        Http::assertSentCount(2);
        Http::assertSent(function (HttpClientRequest $request) use ($invoice) {
            $decoded = json_decode($request->body(), true);
            $expectedSignature = hash_hmac('sha256', $request->body(), 'super-secret-hmac-key');

            return $request->hasHeader('X-Signature', $expectedSignature)
                && ($decoded['invoice_id'] ?? null) === $invoice->id
                && ! empty($decoded['file_url'])
                && ! isset($decoded['file_path']);
        });
    }
}
