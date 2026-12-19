<?php

namespace Tests\Feature;

use App\Models\Invoice;
use Database\Seeders\DemoAuditSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OperatorDashboardAndHitlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(DemoAuditSeeder::class);
    }

    public function test_dashboard_metrics_aggregates_finops_kpis_pipeline_and_timeseries(): void
    {
        $resp = $this->getJson('/api/dashboard/metrics');

        $resp->assertOk()
            ->assertJsonStructure([
                'kpis' => [
                    'protected_savings',
                    'blocked_discrepancies_count',
                    'prevented_duplicates_count',
                    'total_llm_cost_usd',
                    'avg_cost_per_invoice_usd',
                    'total_tokens',
                    'provider_breakdown' => ['openai', 'anthropic', 'heuristic'],
                    'avg_latency_ms',
                    'p95_latency_ms',
                    'fallback_rate_pct',
                    'total_audit_runs',
                ],
                'pipeline' => [
                    'total_invoices',
                    'breakdown' => ['auto_approved', 'approved_by_human', 'needs_review', 'rejected', 'processing'],
                    'evidence_grounding_rate_pct',
                ],
                'timeseries',
            ]);

        $this->assertSame(5, $resp->json('pipeline.total_invoices'));
        $this->assertSame(100, (int) $resp->json('pipeline.evidence_grounding_rate_pct'));
        $this->assertGreaterThan(0, $resp->json('kpis.protected_savings'));
    }

    public function test_invoices_list_supports_status_filter_search_and_status_counts(): void
    {
        $all = $this->getJson('/api/invoices');
        $all->assertOk()
            ->assertJsonPath('status_counts.all', 5)
            ->assertJsonPath('status_counts.needs_review', 2);

        $filtered = $this->getJson('/api/invoices?status=needs_review&search=INV-2026-9841');
        $filtered->assertOk();
        $this->assertCount(1, $filtered->json('data'));
        $this->assertSame('INV-2026-9841', $filtered->json('data.0.invoice_number'));
    }

    public function test_invoice_detail_returns_po_items_extracted_payload_and_discrepancies(): void
    {
        $invoice = Invoice::where('invoice_number', 'INV-2026-9841')->firstOrFail();

        $resp = $this->getJson("/api/invoices/{$invoice->id}");

        $resp->assertOk()
            ->assertJsonPath('invoice_number', 'INV-2026-9841')
            ->assertJsonStructure([
                'id',
                'status',
                'pdf_url',
                'extracted_payload' => ['items'],
                'purchase_order'    => ['po_number', 'items'],
                'latest_audit_run'  => ['model_used', 'confidence_score', 'discrepancies'],
            ]);
    }

    public function test_human_review_approves_or_rejects_and_enforces_immutability_on_approved_by_human(): void
    {
        $needsReview = Invoice::where('invoice_number', 'INV-2026-9841')->firstOrFail();

        // 1. Human operator approves invoice with notes
        $approveResp = $this->postJson("/api/invoices/{$needsReview->id}/review", [
            'decision'      => 'approve',
            'reviewer_name' => 'João Santana',
            'notes'         => 'Price delta authorized via commercial addendum #12.',
        ]);

        $approveResp->assertOk()
            ->assertJsonPath('invoice.status', 'approved_by_human')
            ->assertJsonPath('invoice.reviewed_by', 'João Santana');

        // 2. Subsequent attempt to reject an already human-approved invoice -> 409 Conflict (immutable!)
        $secondAttempt = $this->postJson("/api/invoices/{$needsReview->id}/review", [
            'decision' => 'reject',
            'notes'    => 'Changed my mind',
        ]);
        $secondAttempt->assertStatus(409);

        // 3. Cannot review an invoice still in 'processing'
        $processing = Invoice::create([
            'file_path'       => 'invoices/demo-INV-2026-9842.pdf',
            'status'          => 'processing',
            'idempotency_key' => 'idem-still-processing',
        ]);
        $this->postJson("/api/invoices/{$processing->id}/review", ['decision' => 'approve'])
            ->assertStatus(409);

        // 4. Rejects garbage special characters in reviewer_name (422) and strips HTML tags in notes
        $anotherReview = Invoice::where('invoice_number', 'INV-2026-9840')->firstOrFail();
        $this->postJson("/api/invoices/{$anotherReview->id}/review", [
            'decision'      => 'approve',
            'reviewer_name' => 'Analyst $%$%@#%&*&"<script>',
            'notes'         => 'test',
        ])->assertStatus(422)->assertJsonValidationErrors(['reviewer_name']);

        $cleanResp = $this->postJson("/api/invoices/{$anotherReview->id}/review", [
            'decision'      => 'approve',
            'reviewer_name' => 'João Santana (AP Lead)',
            'notes'         => "Approved after check <script>alert('xss')</script> ok.",
        ]);
        $cleanResp->assertOk()
            ->assertJsonPath('invoice.reviewed_by', 'João Santana (AP Lead)')
            ->assertJsonPath('invoice.review_notes', "Approved after check alert('xss') ok.");
    }

    public function test_invoice_pdf_endpoint_streams_valid_one_page_pdf_and_shows_po_detail(): void
    {
        $invoice = Invoice::where('invoice_number', 'INV-2026-9842')->firstOrFail();

        $pdfResp = $this->get("/api/invoices/{$invoice->id}/file");
        $pdfResp->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('/Count 1', $pdfResp->streamedContent());

        $poList = $this->getJson('/api/purchase-orders')->assertOk()->assertJsonCount(25, 'data');
        $firstPoId = $poList->json('data.0.id');
        $this->getJson("/api/purchase-orders/{$firstPoId}")
            ->assertOk()
            ->assertJsonStructure(['id', 'po_number', 'vendor', 'items', 'invoices']);

        $this->getJson('/api/vendors')->assertOk()->assertJsonCount(10, 'data');
    }
}
