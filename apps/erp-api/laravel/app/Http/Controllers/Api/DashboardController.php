<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditDiscrepancy;
use App\Models\AuditRun;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function metrics(): JsonResponse
    {
        $runs = AuditRun::query()
            ->orderBy('created_at')
            ->get([
                'id',
                'invoice_id',
                'model_used',
                'fallback_triggered',
                'input_tokens',
                'output_tokens',
                'estimated_cost_usd',
                'latency_ms',
                'confidence_score',
                'decision',
                'reasoning_summary',
                'created_at',
            ]);

        $totalRuns = $runs->count();

        // Protected Savings: discrepâncias detectadas em faturas retidas (needs_review) ou bloqueadas (rejected)
        $protectedSavings = (float) AuditDiscrepancy::query()
            ->whereHas('auditRun.invoice', fn ($q) => $q->whereIn('status', ['rejected', 'needs_review']))
            ->sum('financial_impact');

        $blockedDiscrepanciesCount = AuditDiscrepancy::query()
            ->whereHas('auditRun.invoice', fn ($q) => $q->whereIn('status', ['rejected', 'needs_review']))
            ->count();

        $preventedDuplicatesCount = AuditDiscrepancy::query()
            ->where('type', 'duplicate_invoice')
            ->count();

        // Evidence Grounding rate
        $totalDiscrepancies = AuditDiscrepancy::count();
        $groundedDiscrepancies = AuditDiscrepancy::query()
            ->whereNotNull('evidence_quote')
            ->where('evidence_quote', '!=', '')
            ->count();
        $evidenceGroundingPct = $totalDiscrepancies > 0
            ? round(($groundedDiscrepancies / $totalDiscrepancies) * 100, 2)
            : 100.0;

        // Custos & Tokens FinOps
        $totalCostUsd = round((float) $runs->sum(fn ($r) => (float) $r->estimated_cost_usd), 6);
        $avgCostUsd = $totalRuns > 0 ? round($totalCostUsd / $totalRuns, 6) : 0.0;
        $totalInputTokens = (int) $runs->sum('input_tokens');
        $totalOutputTokens = (int) $runs->sum('output_tokens');

        // Distribuição por provedor / engine
        $providerCounts = ['openai' => 0, 'anthropic' => 0, 'heuristic' => 0];
        foreach ($runs as $run) {
            $model = strtolower((string) $run->model_used);
            if (str_contains($model, 'claude') || str_contains($model, 'anthropic')) {
                $providerCounts['anthropic']++;
            } elseif (str_contains($model, 'gpt') || str_contains($model, 'o1') || str_contains($model, 'o3') || str_contains($model, 'openai')) {
                $providerCounts['openai']++;
            } else {
                $providerCounts['heuristic']++;
            }
        }

        $providerBreakdown = [];
        foreach ($providerCounts as $provider => $count) {
            $providerBreakdown[$provider] = [
                'count' => $count,
                'pct'   => $totalRuns > 0 ? round(($count / $totalRuns) * 100, 1) : 0.0,
            ];
        }

        // Latência média e P95
        $latencies = $runs->pluck('latency_ms')->map(fn ($v) => (int) $v)->sort()->values();
        $avgLatencyMs = $totalRuns > 0 ? (int) round($latencies->avg()) : 0;
        $p95Index = $totalRuns > 0 ? max(0, (int) ceil($totalRuns * 0.95) - 1) : 0;
        $p95LatencyMs = $totalRuns > 0 ? (int) ($latencies[$p95Index] ?? 0) : 0;

        // Taxa de Fallback e Fail-Closed
        $fallbackCount = $runs->where('fallback_triggered', true)->count();
        $failClosedCount = $runs->filter(
            fn ($r) => str_contains(strtolower((string) $r->reasoning_summary), 'erp tools unavailable')
        )->count();
        $degradedTotal = $runs->filter(
            fn ($r) => $r->fallback_triggered || str_contains(strtolower((string) $r->reasoning_summary), 'erp tools unavailable')
        )->count();
        $fallbackRatePct = $totalRuns > 0 ? round(($degradedTotal / $totalRuns) * 100, 2) : 0.0;

        // Pipeline Breakdown por status da fatura
        $invoiceCounts = Invoice::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $totalInvoices = (int) $invoiceCounts->sum();
        $statuses = ['auto_approved', 'approved_by_human', 'needs_review', 'rejected', 'processing'];
        $pipelineBreakdown = [];
        foreach ($statuses as $st) {
            $cnt = (int) ($invoiceCounts[$st] ?? 0);
            $pipelineBreakdown[$st] = [
                'count' => $cnt,
                'pct'   => $totalInvoices > 0 ? round(($cnt / $totalInvoices) * 100, 1) : 0.0,
            ];
        }

        // Série temporal (agrupada por dia nos últimos 30 dias; se houver poucos dias, expõe por execução recente)
        $groupedByDay = $runs->groupBy(fn ($r) => optional($r->created_at)->format('Y-m-d') ?? now()->toDateString());
        $timeseries = [];
        $cumulativeCost = 0.0;

        if ($groupedByDay->count() >= 3) {
            foreach ($groupedByDay->take(-30) as $day => $dayRuns) {
                $dayCost = (float) $dayRuns->sum(fn ($r) => (float) $r->estimated_cost_usd);
                $cumulativeCost += $dayCost;
                $timeseries[] = [
                    'label'               => date('M d', strtotime($day)),
                    'date'                => $day,
                    'avg_latency_ms'      => (int) round($dayRuns->avg('latency_ms')),
                    'cost_usd'            => round($dayCost, 6),
                    'cumulative_cost_usd' => round($cumulativeCost, 6),
                    'tokens'              => (int) ($dayRuns->sum('input_tokens') + $dayRuns->sum('output_tokens')),
                    'runs_count'          => $dayRuns->count(),
                ];
            }
        } else {
            foreach ($runs->take(-20) as $run) {
                $runCost = (float) $run->estimated_cost_usd;
                $cumulativeCost += $runCost;
                $timeseries[] = [
                    'label'               => "#{$run->id}",
                    'date'                => optional($run->created_at)->toIso8601String(),
                    'avg_latency_ms'      => (int) $run->latency_ms,
                    'cost_usd'            => round($runCost, 6),
                    'cumulative_cost_usd' => round($cumulativeCost, 6),
                    'tokens'              => (int) ($run->input_tokens + $run->output_tokens),
                    'runs_count'          => 1,
                ];
            }
        }

        return response()->json([
            'kpis' => [
                'protected_savings'           => round($protectedSavings, 2),
                'blocked_discrepancies_count' => $blockedDiscrepanciesCount,
                'prevented_duplicates_count'  => $preventedDuplicatesCount,
                'total_llm_cost_usd'          => $totalCostUsd,
                'avg_cost_per_invoice_usd'    => $avgCostUsd,
                'total_input_tokens'          => $totalInputTokens,
                'total_output_tokens'         => $totalOutputTokens,
                'total_tokens'                => $totalInputTokens + $totalOutputTokens,
                'provider_breakdown'          => $providerBreakdown,
                'avg_latency_ms'              => $avgLatencyMs,
                'p95_latency_ms'              => $p95LatencyMs,
                'fallback_rate_pct'           => $fallbackRatePct,
                'fallback_runs_count'         => $fallbackCount,
                'fail_closed_runs_count'      => $failClosedCount,
                'total_audit_runs'            => $totalRuns,
            ],
            'pipeline' => [
                'total_invoices'              => $totalInvoices,
                'breakdown'                   => $pipelineBreakdown,
                'evidence_grounding_rate_pct' => $evidenceGroundingPct,
            ],
            'timeseries' => $timeseries,
        ]);
    }

    public function purchaseOrders(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $orders = PurchaseOrder::query()
            ->with(['vendor:id,name,tax_id,risk_tier', 'items'])
            ->withCount('invoices')
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where('po_number', 'like', $like)
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'like', $like));
            })
            ->orderBy('po_number')
            ->get();

        return response()->json(['data' => $orders]);
    }

    public function showPurchaseOrder(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $purchaseOrder->load([
            'vendor',
            'items',
            'invoices' => fn ($q) => $q->with('latestAuditRun:id,invoice_id,confidence_score,decision,latency_ms')->latest('id'),
        ]);

        return response()->json($purchaseOrder);
    }

    public function vendors(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $vendors = Vendor::query()
            ->withCount(['purchaseOrders', 'invoices'])
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where('name', 'like', $like)->orWhere('tax_id', 'like', $like);
            })
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $vendors]);
    }
}
