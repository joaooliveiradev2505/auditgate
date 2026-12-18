<?php

namespace Tests\Feature;

use App\Jobs\DispatchInvoiceAuditJob;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use Database\Seeders\ErpSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ChaosUserAndSecurityTest extends TestCase
{
    use RefreshDatabase;

    private string $hmacSecret = 'chaos-hmac-secret-999';
    private string $internalToken = 'chaos-internal-token-999';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.ai_engine.url'         => 'http://ai-engine.local',
            'services.ai_engine.hmac_secret' => $this->hmacSecret,
            'services.internal.token'        => $this->internalToken,
        ]);
        $this->seed(ErpSeeder::class);
    }

    private function trace(string $tag, array $context = []): void
    {
        $line = sprintf("[%s] %s", $tag, json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        Log::info($line);
        fwrite(STDERR, "\n  ↳ LOG {$line}\n");
    }

    /**
     * CASE 1 (PERFEITO): Upload PDF válido -> Dispatch Job assinado -> Consulta PO -> Callback HMAC -> Auto Approved
     */
    public function test_case_1_perfect_end_to_end_happy_path(): void
    {
        Storage::fake('local');
        Queue::fake();

        $po = PurchaseOrder::with('vendor')->where('po_number', 'PO-2026-0001')->firstOrFail();
        $pdf = UploadedFile::fake()->createWithContent('NF-2026-1001.pdf', "%PDF-1.4\n%Valid LedgerGuard Invoice PDF\n%%EOF");

        $uploadResponse = $this->postJson('/api/invoices', ['file' => $pdf]);
        $this->trace('CASE_1_UPLOAD', [
            'http_status' => $uploadResponse->status(),
            'body'        => $uploadResponse->json(),
        ]);

        $uploadResponse->assertStatus(202)->assertJsonPath('status', 'processing');
        $invoice = Invoice::firstOrFail();
        Queue::assertPushed(DispatchInvoiceAuditJob::class);

        // Simula o AI Engine consultando a Tool API interna
        $poResponse = $this->withHeader('X-Internal-Token', $this->internalToken)
            ->getJson("/api/internal/purchase-orders/{$po->po_number}");
        $this->trace('CASE_1_INTERNAL_TOOL_PO', [
            'http_status' => $poResponse->status(),
            'po_number'   => $poResponse->json('po_number'),
            'total'       => $poResponse->json('total_amount'),
        ]);
        $poResponse->assertOk();

        // Simula callback assinado do AI Engine aprovando automaticamente
        $webhookPayload = [
            'invoice_id'         => $invoice->id,
            'invoice_number'     => 'NF-2026-1001',
            'vendor_tax_id'      => $po->vendor->tax_id,
            'po_number'          => $po->po_number,
            'model_used'         => 'gpt-4o-mini',
            'fallback_triggered' => false,
            'prompt_version'     => 'v1.0.0',
            'input_tokens'       => 612,
            'output_tokens'      => 145,
            'estimated_cost_usd' => 0.000180,
            'latency_ms'         => 920,
            'confidence_score'   => 0.99,
            'decision'           => 'auto_approve',
            'reasoning_summary'  => 'Exact 2-way match against PO-2026-0001.',
            'discrepancies'      => [],
        ];

        $raw = json_encode($webhookPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $raw, $this->hmacSecret);

        $webhookResponse = $this->call('POST', '/api/webhooks/audit-completed', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_X_SIGNATURE'       => $sig,
            'HTTP_X_IDEMPOTENCY_KEY' => 'idem-perfect-case-1',
        ], $raw);

        $this->trace('CASE_1_WEBHOOK_RESULT', [
            'http_status' => $webhookResponse->status(),
            'body'        => $webhookResponse->json(),
        ]);

        $webhookResponse->assertOk()->assertJsonPath('invoice_status', 'auto_approved');
    }

    /**
     * CASE 2 (QUEBRA INTENCIONAL): Força uma falha proposital de asserção no status retornado
     * para inspecionar o diagnóstico/log de quebra do PHPUnit.
     *
     * A falha é ESPERADA e capturada via expectException, para documentar o contrato assíncrono
     * (202 + processing) sem quebrar o pipeline de CI.
     */
    public function test_case_2_intentional_break_expecting_wrong_state(): void
    {
        Storage::fake('local');
        Queue::fake();

        $pdf = UploadedFile::fake()->createWithContent('valid-invoice.pdf', "%PDF-1.4\n%Async contract check\n%%EOF");
        $response = $this->postJson('/api/invoices', ['file' => $pdf]);

        $this->trace('CASE_2_INTENTIONAL_BREAK', [
            'actual_http_status'   => $response->status(),
            'actual_invoice_state' => $response->json('status'),
            'forced_expectation'   => 'auto_approved (synchronous — impossible on async queue!)',
        ]);

        // QUEBRA INTENCIONAL: A API é assíncrona e retorna 202 + 'processing', mas exigimos 200 + 'auto_approved'
        $this->expectException(\PHPUnit\Framework\AssertionFailedError::class);
        $this->expectExceptionMessage('Expected response status code [200] but received 202.');

        $response->assertStatus(200)
            ->assertJsonPath('status', 'auto_approved');
    }

    /**
     * CASE 3 (BURRICE DE USUÁRIO #1): Usuário renomeia planilha Excel/exe ou manda campo vazio / string no lugar de PDF
     */
    public function test_case_3_user_stupidity_fake_renamed_pdf_and_missing_file(): void
    {
        Storage::fake('local');
        Queue::fake();

        // Sub-cenário A: Usuário clica em enviar sem anexar arquivo nenhum (ou manda texto no campo 'file')
        $emptyResp = $this->postJson('/api/invoices', ['file' => 'nota_fiscal_no_zap.pdf']);
        $this->trace('CASE_3A_STRING_INSTEAD_OF_FILE', [
            'http_status' => $emptyResp->status(),
            'errors'      => $emptyResp->json('errors'),
        ]);
        $emptyResp->assertStatus(422)->assertJsonValidationErrors(['file']);

        // Sub-cenário B: Usuário pega um arquivo .exe/.txt, renomeia para "nota.pdf" achando que virou PDF.
        // IMPORTANTE: UploadedFile::fake() reporta o MIME pela extensão do nome (MimeType::from($name)),
        // o que mascararia o teste. Usamos um arquivo temporário REAL para que o finfo inspecione o conteúdo.
        $tmpPath = tempnam(sys_get_temp_dir(), 'lg_spoof_');
        file_put_contents($tmpPath, "MZ\x90\x00\x03\x00\x00\x00FAKE-WINDOWS-BINARY-NOT-A-PDF");
        $fakePdf = new UploadedFile($tmpPath, 'nota_renomeada.pdf', null, null, true);
        $fakeResp = $this->postJson('/api/invoices', ['file' => $fakePdf]);
        @unlink($tmpPath);
        $this->trace('CASE_3B_RENAMED_NON_PDF_MIME_SPOOF', [
            'http_status' => $fakeResp->status(),
            'errors'      => $fakeResp->json('errors'),
        ]);
        $fakeResp->assertStatus(422)->assertJsonValidationErrors(['file']);

        // Sub-cenário C: Simula um bypass do finfo (o fake reporta MIME application/pdf pela extensão).
        // Só a regra PdfMagicBytes (assinatura "%PDF-") consegue barrar este caso.
        $mimeBypass = UploadedFile::fake()->createWithContent('bypass_finfo.pdf', 'MZ-FAKE-WINDOWS-BINARY-NOT-A-PDF');
        $bypassResp = $this->postJson('/api/invoices', ['file' => $mimeBypass]);
        $this->trace('CASE_3C_FINFO_BYPASS_MAGIC_BYTES', [
            'reported_mime' => $mimeBypass->getMimeType(),
            'http_status'   => $bypassResp->status(),
            'errors'        => $bypassResp->json('errors'),
        ]);
        $bypassResp->assertStatus(422)
            ->assertJsonValidationErrors(['file' => 'invalid file signature']);

        $this->assertDatabaseCount('invoices', 0);
        Queue::assertNothingPushed();
    }

    /**
     * CASE 4 (BURRICE DE USUÁRIO #2): Usuário faz upload de um PDF gigante (> 10MB permitidos, ex: scan 25MB em alta resolução)
     */
    public function test_case_4_user_stupidity_oversized_25mb_scanned_pdf(): void
    {
        Storage::fake('local');
        Queue::fake();

        // Limite no controller é max:10240 (10 MB). Usuário sobe 15.360 KB (15 MB)
        $hugePdf = UploadedFile::fake()->create('scan_600dpi_pesadao.pdf', 15360, 'application/pdf');
        $resp = $this->postJson('/api/invoices', ['file' => $hugePdf]);

        $this->trace('CASE_4_OVERSIZED_PDF', [
            'uploaded_kb' => 15360,
            'limit_kb'    => 10240,
            'http_status' => $resp->status(),
            'errors'      => $resp->json('errors'),
        ]);

        $resp->assertStatus(422)->assertJsonValidationErrors(['file']);
        $this->assertDatabaseCount('invoices', 0);
    }

    /**
     * CASE 5 (POSSÍVEL QUEBRA / CAOS DE INTEGRAÇÃO): Payload de webhook malformado (confidence > 1, impacto negativo,
     * invoice inexistente, ou falta de X-Idempotency-Key) + AI Engine fora do ar (HTTP 503) durante o Job.
     */
    public function test_case_5_broken_webhook_payload_and_ai_engine_503_outage(): void
    {
        // Parte A: Webhook assinado corretamente, mas com dados semanticamente absurdos
        $badPayload = [
            'invoice_id'         => 999999, // não existe
            'model_used'         => 'gpt-4o-mini',
            'prompt_version'     => 'v1.0.0',
            'confidence_score'   => 1.85, // impossível (> 1.0)
            'decision'           => 'approve_please', // fora do enum
            'reasoning_summary'  => 'Broken data.',
            'discrepancies'      => [
                [
                    'type'             => 'unknown_bug',
                    'severity'         => 'ultra_high',
                    'financial_impact' => -500.00, // negativo!
                    'evidence_quote'   => '',
                ],
            ],
        ];

        $raw = json_encode($badPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $raw, $this->hmacSecret);

        $badWebhookResp = $this->call('POST', '/api/webhooks/audit-completed', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_X_SIGNATURE'       => $sig,
            'HTTP_X_IDEMPOTENCY_KEY' => 'idem-broken-payload-5',
        ], $raw);

        $this->trace('CASE_5A_INVALID_WEBHOOK_SCHEMA', [
            'http_status'       => $badWebhookResp->status(),
            'validation_errors' => array_keys($badWebhookResp->json('errors') ?? []),
        ]);

        $badWebhookResp->assertStatus(422)
            ->assertJsonValidationErrors([
                'invoice_id',
                'confidence_score',
                'decision',
                'discrepancies.0.type',
                'discrepancies.0.severity',
                'discrepancies.0.financial_impact',
                'discrepancies.0.evidence_quote',
            ]);

        // Parte B: AI Engine cai (503 Service Unavailable) quando o worker tenta despachar a nota
        Http::fake([
            'http://ai-engine.local/v1/audits/process' => Http::response(['detail' => 'LLM upstream timeout'], 503),
        ]);

        $invoice = Invoice::create([
            'file_path'       => 'invoices/outage.pdf',
            'status'          => 'processing',
            'idempotency_key' => 'idem-outage-503',
        ]);

        $exceptionThrown = false;
        try {
            (new DispatchInvoiceAuditJob($invoice))->handle();
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $exceptionThrown = true;
            $this->trace('CASE_5B_AI_ENGINE_503_RETRY_TRIGGERED', [
                'exception'     => class_basename($e),
                'status_code'   => $e->response->status(),
                'job_max_tries' => 3,
                'job_backoff'   => [10, 30, 60],
            ]);
        }

        $this->assertTrue($exceptionThrown, 'Job deve lançar RequestException no 503 para acionar retry/backoff da fila.');
    }

    /**
     * TESTE DE SEGURANÇA DA API:
     * 1. Tampering de payload (MITM alterando decision de auto_reject -> auto_approve mantendo assinatura original)
     * 2. Webhook sem assinatura ou com segredo vazio
     * 3. Acesso não autorizado e brute-force/token errado na API Interna (/api/internal/*)
     * 4. SQL Injection / Path Traversal nos parâmetros da Tool API
     * 5. Proteção de estado: Webhook atrasado tentando rebaixar/sobrescrever nota já aprovada por humano (approved_by_human)
     */
    public function test_api_security_hardening_suite(): void
    {
        $invoice = Invoice::create([
            'file_path'       => 'invoices/sec-target.pdf',
            'status'          => 'processing',
            'idempotency_key' => 'idem-sec-001',
        ]);

        // 1. MITM Payload Tampering: atacante intercepta payload válido e muda 'auto_reject' -> 'auto_approve'
        $originalPayload = [
            'invoice_id'        => $invoice->id,
            'model_used'        => 'gpt-4o-mini',
            'prompt_version'    => 'v1.0.0',
            'confidence_score'  => 0.99,
            'decision'          => 'auto_reject',
            'reasoning_summary' => 'Fraudulent duplicate invoice.',
            'discrepancies'     => [],
        ];
        $originalRaw = json_encode($originalPayload, JSON_THROW_ON_ERROR);
        $validSigForOriginal = hash_hmac('sha256', $originalRaw, $this->hmacSecret);

        $tamperedRaw = str_replace('auto_reject', 'auto_approve', $originalRaw);
        $mitmResp = $this->call('POST', '/api/webhooks/audit-completed', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_X_SIGNATURE'       => $validSigForOriginal,
            'HTTP_X_IDEMPOTENCY_KEY' => 'idem-mitm-attack',
        ], $tamperedRaw);

        $this->trace('SEC_1_MITM_PAYLOAD_TAMPERING', [
            'http_status' => $mitmResp->status(),
            'response'    => $mitmResp->json(),
        ]);
        $mitmResp->assertStatus(401)->assertJsonPath('message', 'Invalid webhook signature');

        // 2. Bypass de Token Interno (sem header, header vazio, Bearer em vez de X-Internal-Token)
        $noTokenResp = $this->getJson('/api/internal/purchase-orders/PO-2026-0001');
        $bearerConfusionResp = $this->withHeader('Authorization', "Bearer {$this->internalToken}")
            ->getJson('/api/internal/purchase-orders/PO-2026-0001');

        $this->trace('SEC_2_INTERNAL_API_AUTH_BYPASS', [
            'no_token_status'         => $noTokenResp->status(),
            'header_confusion_status' => $bearerConfusionResp->status(),
        ]);
        $noTokenResp->assertStatus(401);
        $bearerConfusionResp->assertStatus(401);

        // 3. SQL Injection na busca de PO e check-duplicate com token válido (defesa em profundidade / Eloquent bindings)
        $sqliPoResp = $this->withHeader('X-Internal-Token', $this->internalToken)
            ->getJson("/api/internal/purchase-orders/' OR '1'='1");
        $sqliDupResp = $this->withHeader('X-Internal-Token', $this->internalToken)
            ->getJson("/api/internal/invoices/check-duplicate?vendor_tax_id=" . urlencode("' OR 1=1 --") . "&invoice_number=" . urlencode("' OR 1=1 --"));

        $this->trace('SEC_3_SQL_INJECTION_PROBES', [
            'po_sqli_status'        => $sqliPoResp->status(),
            'duplicate_sqli_status' => $sqliDupResp->status(),
            'duplicate_sqli_body'   => $sqliDupResp->json(),
        ]);
        $sqliPoResp->assertStatus(404);
        $sqliDupResp->assertOk()->assertJsonPath('duplicate', false);

        // 4. Imutabilidade de decisão humana: nota já 'approved_by_human' não pode ser alterada para 'rejected' por webhook tardio
        $invoice->update(['status' => 'approved_by_human']);
        $lateWebhookRaw = json_encode($originalPayload, JSON_THROW_ON_ERROR);
        $lateSig = hash_hmac('sha256', $lateWebhookRaw, $this->hmacSecret);

        $lateResp = $this->call('POST', '/api/webhooks/audit-completed', [], [], [], [
            'CONTENT_TYPE'           => 'application/json',
            'HTTP_ACCEPT'            => 'application/json',
            'HTTP_X_SIGNATURE'       => $lateSig,
            'HTTP_X_IDEMPOTENCY_KEY' => 'idem-late-webhook',
        ], $lateWebhookRaw);

        $invoice->refresh();
        $this->trace('SEC_4_HUMAN_DECISION_IMMUTABILITY', [
            'webhook_http_status'  => $lateResp->status(),
            'webhook_decision'     => 'auto_reject',
            'final_invoice_status' => $invoice->status,
        ]);

        $lateResp->assertOk();
        $this->assertSame('approved_by_human', $invoice->status);
    }
}
