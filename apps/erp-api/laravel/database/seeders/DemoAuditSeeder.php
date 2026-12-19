<?php

namespace Database\Seeders;

use App\Models\AuditRun;
use App\Models\Invoice;
use App\Models\PurchaseOrder;
use App\Models\Vendor;
use App\Support\SimplePdfGenerator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

class DemoAuditSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ErpSeeder::class);

        $disk = (string) config('filesystems.invoices_disk', 'local');

        $po1 = PurchaseOrder::with(['vendor', 'items'])->where('po_number', 'PO-2026-0001')->firstOrFail();
        $po2 = PurchaseOrder::with(['vendor', 'items'])->where('po_number', 'PO-2026-0002')->firstOrFail();
        $po4 = PurchaseOrder::with(['vendor', 'items'])->where('po_number', 'PO-2026-0004')->firstOrFail();
        $po7 = PurchaseOrder::with(['vendor', 'items'])->where('po_number', 'PO-2026-0007')->firstOrFail();
        $orphanVendor = Vendor::where('tax_id', '34567890000172')->firstOrFail();

        $cases = [
            // 1. Clean 2-Way Match -> auto_approved
            [
                'idem'      => 'demo-inv-9842',
                'number'    => 'INV-2026-9842',
                'vendor_id' => $po1->vendor_id,
                'po_id'     => $po1->id,
                'status'    => 'auto_approved',
                'days_ago'  => 5,
                'extracted' => [
                    'invoice_number' => 'INV-2026-9842',
                    'vendor_name'    => $po1->vendor->name,
                    'vendor_tax_id'  => $po1->vendor->tax_id,
                    'po_number'      => $po1->po_number,
                    'currency'       => $po1->currency,
                    'total_amount'   => (float) $po1->total_amount,
                    'items'          => $po1->items->map(fn ($i) => [
                        'sku'            => $i->sku,
                        'description'    => $i->description,
                        'quantity'       => (int) $i->quantity,
                        'unit_price'     => (float) $i->unit_price,
                        'tax_rate'       => (float) $i->tax_rate,
                        'line_total'     => (float) ($i->quantity * $i->unit_price),
                        'raw_line_quote' => "{$i->sku} | {$i->description} | Qty: {$i->quantity} | Unit: {$i->unit_price} | Tax: {$i->tax_rate}%",
                    ])->values()->all(),
                ],
                'run' => [
                    'model_used'         => 'gpt-4o-mini',
                    'fallback_triggered' => false,
                    'input_tokens'       => 640,
                    'output_tokens'      => 155,
                    'estimated_cost_usd' => 0.000189,
                    'latency_ms'         => 385,
                    'confidence_score'   => 0.98,
                    'decision'           => 'auto_approve',
                    'reasoning_summary'  => "Matched cleanly against {$po1->po_number} with zero discrepancies.",
                    'discrepancies'      => [],
                ],
            ],
            // 2. Unit Price Inflation (<10% variance) -> needs_review (ideal for HITL side-by-side diff!)
            [
                'idem'      => 'demo-inv-9841',
                'number'    => 'INV-2026-9841',
                'vendor_id' => $po4->vendor_id,
                'po_id'     => $po4->id,
                'status'    => 'needs_review',
                'days_ago'  => 3,
                'extracted' => (function () use ($po4) {
                    $items = [];
                    $total = 0.0;
                    foreach ($po4->items as $idx => $i) {
                        $inflatedUnit = $idx === 0 ? (float) $i->unit_price + 70.00 : (float) $i->unit_price;
                        $lineTotal = $i->quantity * $inflatedUnit;
                        $total += $lineTotal;
                        $items[] = [
                            'sku'            => $i->sku,
                            'description'    => $i->description,
                            'quantity'       => (int) $i->quantity,
                            'unit_price'     => $inflatedUnit,
                            'tax_rate'       => (float) $i->tax_rate,
                            'line_total'     => $lineTotal,
                            'raw_line_quote' => "{$i->sku} | {$i->description} | Qty: {$i->quantity} | Unit: " . number_format($inflatedUnit, 2, '.', '') . " | Total: " . number_format($lineTotal, 2, '.', ''),
                        ];
                    }
                    return [
                        'invoice_number' => 'INV-2026-9841',
                        'vendor_name'    => $po4->vendor->name,
                        'vendor_tax_id'  => $po4->vendor->tax_id,
                        'po_number'      => $po4->po_number,
                        'currency'       => $po4->currency,
                        'total_amount'   => $total,
                        'items'          => $items,
                    ];
                })(),
                'run' => (function () use ($po4) {
                    $first = $po4->items->first();
                    $inflated = (float) $first->unit_price + 70.00;
                    $impact = 70.00 * $first->quantity;
                    return [
                        'model_used'         => 'claude-3-5-haiku-latest',
                        'fallback_triggered' => true,
                        'input_tokens'       => 820,
                        'output_tokens'      => 215,
                        'estimated_cost_usd' => 0.001516,
                        'latency_ms'         => 1240,
                        'confidence_score'   => 0.92,
                        'decision'           => 'human_review',
                        'reasoning_summary'  => 'Detected 1 discrepancy(ies) across invoice INV-2026-9841.',
                        'discrepancies'      => [
                            [
                                'type'             => 'price_mismatch',
                                'severity'         => 'medium',
                                'expected_value'   => number_format((float) $first->unit_price, 2, '.', ''),
                                'found_value'      => number_format($inflated, 2, '.', ''),
                                'financial_impact' => $impact,
                                'evidence_quote'   => "{$first->sku} | {$first->description} | Qty: {$first->quantity} | Unit: " . number_format($inflated, 2, '.', '') . " | Total: " . number_format($first->quantity * $inflated, 2, '.', ''),
                            ],
                        ],
                    ];
                })(),
            ],
            // 3. Missing PO in ERP -> needs_review
            [
                'idem'      => 'demo-inv-9840',
                'number'    => 'INV-2026-9840',
                'vendor_id' => $orphanVendor->id,
                'po_id'     => null,
                'status'    => 'needs_review',
                'days_ago'  => 2,
                'extracted' => [
                    'invoice_number' => 'INV-2026-9840',
                    'vendor_name'    => $orphanVendor->name,
                    'vendor_tax_id'  => $orphanVendor->tax_id,
                    'po_number'      => 'PO-2026-9991',
                    'currency'       => 'BRL',
                    'total_amount'   => 4180.00,
                    'items'          => [
                        [
                            'sku'            => 'ERG-CHR-09',
                            'description'    => 'Ergonomic Task Chair Mesh Pro',
                            'quantity'       => 4,
                            'unit_price'     => 1045.00,
                            'tax_rate'       => 7.00,
                            'line_total'     => 4180.00,
                            'raw_line_quote' => 'ERG-CHR-09 | Ergonomic Task Chair Mesh Pro | Qty: 4 | Unit: 1045.00 | Total: 4180.00',
                        ],
                    ],
                ],
                'run' => [
                    'model_used'         => 'gpt-4o-mini',
                    'fallback_triggered' => false,
                    'input_tokens'       => 590,
                    'output_tokens'      => 140,
                    'estimated_cost_usd' => 0.000173,
                    'latency_ms'         => 520,
                    'confidence_score'   => 0.84,
                    'decision'           => 'human_review',
                    'reasoning_summary'  => 'Detected 1 discrepancy(ies) across invoice INV-2026-9840.',
                    'discrepancies'      => [
                        [
                            'type'             => 'po_not_found',
                            'severity'         => 'medium',
                            'expected_value'   => 'Valid open Purchase Order in ERP',
                            'found_value'      => 'PO-2026-9991',
                            'financial_impact' => 4180.00,
                            'evidence_quote'   => 'PO reference: PO-2026-9991',
                        ],
                    ],
                ],
            ],
            // 4. Critical Phantom Item (>10% PO total) -> rejected (auto_reject)
            [
                'idem'      => 'demo-inv-9839',
                'number'    => 'INV-2026-9839',
                'vendor_id' => $po7->vendor_id,
                'po_id'     => $po7->id,
                'status'    => 'rejected',
                'days_ago'  => 1,
                'extracted' => (function () use ($po7) {
                    $items = $po7->items->map(fn ($i) => [
                        'sku'            => $i->sku,
                        'description'    => $i->description,
                        'quantity'       => (int) $i->quantity,
                        'unit_price'     => (float) $i->unit_price,
                        'tax_rate'       => (float) $i->tax_rate,
                        'line_total'     => (float) ($i->quantity * $i->unit_price),
                        'raw_line_quote' => "{$i->sku} | {$i->description} | Qty: {$i->quantity} | Unit: {$i->unit_price}",
                    ])->values()->all();
                    $items[] = [
                        'sku'            => 'PHN-FEE-99',
                        'description'    => 'Uncontracted Emergency Onboarding Retainer',
                        'quantity'       => 1,
                        'unit_price'     => 3850.00,
                        'tax_rate'       => 0.0,
                        'line_total'     => 3850.00,
                        'raw_line_quote' => 'PHN-FEE-99 | Uncontracted Emergency Onboarding Retainer | Qty: 1 | Unit: 3850.00 | Total: 3850.00',
                    ];
                    return [
                        'invoice_number' => 'INV-2026-9839',
                        'vendor_name'    => $po7->vendor->name,
                        'vendor_tax_id'  => $po7->vendor->tax_id,
                        'po_number'      => $po7->po_number,
                        'currency'       => $po7->currency,
                        'total_amount'   => (float) $po7->total_amount + 3850.00,
                        'items'          => $items,
                    ];
                })(),
                'run' => [
                    'model_used'         => 'gpt-4o-mini',
                    'fallback_triggered' => false,
                    'input_tokens'       => 740,
                    'output_tokens'      => 190,
                    'estimated_cost_usd' => 0.000225,
                    'latency_ms'         => 445,
                    'confidence_score'   => 0.96,
                    'decision'           => 'auto_reject',
                    'reasoning_summary'  => 'Detected 1 discrepancy(ies) across invoice INV-2026-9839.',
                    'discrepancies'      => [
                        [
                            'type'             => 'phantom_item',
                            'severity'         => 'critical',
                            'expected_value'   => 'Item present on approved PO',
                            'found_value'      => 'PHN-FEE-99 (Uncontracted Emergency Onboarding Retainer)',
                            'financial_impact' => 3850.00,
                            'evidence_quote'   => 'PHN-FEE-99 | Uncontracted Emergency Onboarding Retainer | Qty: 1 | Unit: 3850.00 | Total: 3850.00',
                        ],
                    ],
                ],
            ],
            // 5. Previously reviewed & approved by human -> immutable state
            [
                'idem'          => 'demo-inv-9838',
                'number'        => 'INV-2026-9838',
                'vendor_id'     => $po2->vendor_id,
                'po_id'         => $po2->id,
                'status'        => 'approved_by_human',
                'reviewed_by'   => 'Marina Costa (AP Lead)',
                'review_notes'  => 'Pre-approved freight surcharge amendment confirmed via email.',
                'days_ago'      => 0,
                'extracted'     => [
                    'invoice_number' => 'INV-2026-9838',
                    'vendor_name'    => $po2->vendor->name,
                    'vendor_tax_id'  => $po2->vendor->tax_id,
                    'po_number'      => $po2->po_number,
                    'currency'       => $po2->currency,
                    'total_amount'   => (float) $po2->total_amount,
                    'items'          => $po2->items->map(fn ($i) => [
                        'sku'            => $i->sku,
                        'description'    => $i->description,
                        'quantity'       => (int) $i->quantity,
                        'unit_price'     => (float) $i->unit_price,
                        'tax_rate'       => (float) $i->tax_rate,
                        'line_total'     => (float) ($i->quantity * $i->unit_price),
                        'raw_line_quote' => "{$i->sku} | {$i->description} | Qty: {$i->quantity} | Unit: {$i->unit_price}",
                    ])->values()->all(),
                ],
                'run' => [
                    'model_used'         => 'heuristic-local-v1',
                    'fallback_triggered' => false,
                    'input_tokens'       => 0,
                    'output_tokens'      => 0,
                    'estimated_cost_usd' => 0.0,
                    'latency_ms'         => 18,
                    'confidence_score'   => 0.91,
                    'decision'           => 'human_review',
                    'reasoning_summary'  => "Confidence below 0.95 threshold for {$po2->po_number}; routed to HITL.",
                    'discrepancies'      => [],
                ],
            ],
        ];

        foreach ($cases as $c) {
            $ts = now()->subDays($c['days_ago']);
            $ext = $c['extracted'];
            $pdfPath = "invoices/demo-{$c['number']}.pdf";

            $pdfLines = [
                "AUDITGATE SUPPLIER INVOICE - {$c['number']}",
                str_repeat('=', 66),
                "INVOICE #: {$c['number']}",
                "VENDOR   : " . ($ext['vendor_name'] ?? 'N/A'),
                "CNPJ     : " . ($ext['vendor_tax_id'] ?? 'N/A'),
                "PO REF   : " . ($ext['po_number'] ?? 'MISSING'),
                "CURRENCY : " . ($ext['currency'] ?? 'BRL'),
                "ISSUED   : " . $ts->format('Y-m-d H:i:s'),
                str_repeat('-', 66),
                "LINE ITEMS (VERBATIM SOURCE):",
                "",
            ];
            foreach ($ext['items'] ?? [] as $item) {
                $pdfLines[] = $item['raw_line_quote'];
            }
            $pdfLines[] = "";
            $pdfLines[] = str_repeat('-', 66);
            $pdfLines[] = sprintf("TOTAL AMOUNT: %s %s", $ext['currency'] ?? 'BRL', number_format((float) ($ext['total_amount'] ?? 0), 2, '.', ','));

            Storage::disk($disk)->put($pdfPath, SimplePdfGenerator::render($pdfLines));

            $invoice = Invoice::updateOrCreate(
                ['idempotency_key' => $c['idem']],
                [
                    'invoice_number'    => $c['number'],
                    'vendor_id'         => $c['vendor_id'],
                    'purchase_order_id' => $c['po_id'],
                    'file_path'         => $pdfPath,
                    'status'            => $c['status'],
                    'extracted_payload' => $c['extracted'],
                    'reviewed_by'       => $c['reviewed_by'] ?? null,
                    'review_notes'      => $c['review_notes'] ?? null,
                    'reviewed_at'       => isset($c['reviewed_by']) ? $ts : null,
                    'created_at'        => $ts,
                    'updated_at'        => $ts,
                ]
            );

            $runKey = $c['idem'] . '-run-1';
            $runData = $c['run'];
            $discrepancies = $runData['discrepancies'];
            unset($runData['discrepancies']);

            $auditRun = AuditRun::updateOrCreate(
                ['idempotency_key' => $runKey],
                array_merge($runData, [
                    'invoice_id'     => $invoice->id,
                    'prompt_version' => 'v1.0.0',
                    'created_at'     => $ts,
                    'updated_at'     => $ts,
                ])
            );

            if ($auditRun->discrepancies()->count() === 0 && ! empty($discrepancies)) {
                $auditRun->discrepancies()->createMany($discrepancies);
            }
        }
    }
}
