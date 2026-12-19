<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\DispatchInvoiceAuditJob;
use App\Models\Invoice;
use App\Rules\PdfMagicBytes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class InvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('search', ''));
        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);

        $query = Invoice::query()
            ->with([
                'vendor:id,name,tax_id,risk_tier',
                'purchaseOrder:id,po_number,currency,total_amount,status',
                'latestAuditRun.discrepancies',
            ])
            ->when(
                $status !== '' && $status !== 'all',
                fn ($q) => $q->where('status', $status),
            )
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where(function ($sub) use ($like) {
                    $sub->where('invoice_number', 'like', $like)
                        ->orWhere('idempotency_key', 'like', $like)
                        ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'like', $like)->orWhere('tax_id', 'like', $like))
                        ->orWhereHas('purchaseOrder', fn ($pq) => $pq->where('po_number', 'like', $like));
                });
            })
            ->latest('id');

        $paginated = $query->paginate($perPage);

        $rawCounts = Invoice::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $statusCounts = [
            'all'               => (int) $rawCounts->sum(),
            'needs_review'      => (int) ($rawCounts['needs_review'] ?? 0),
            'auto_approved'     => (int) ($rawCounts['auto_approved'] ?? 0),
            'approved_by_human' => (int) ($rawCounts['approved_by_human'] ?? 0),
            'rejected'          => (int) ($rawCounts['rejected'] ?? 0),
            'processing'        => (int) ($rawCounts['processing'] ?? 0),
        ];

        return response()->json([
            'data'          => $paginated->items(),
            'meta'          => [
                'current_page' => $paginated->currentPage(),
                'last_page'    => $paginated->lastPage(),
                'per_page'     => $paginated->perPage(),
                'total'        => $paginated->total(),
            ],
            'status_counts' => $statusCounts,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'file' => [
                'required',
                'file',
                'max:10240',
                'mimes:pdf',
                'mimetypes:application/pdf',
                new PdfMagicBytes(),
            ],
        ]);

        $disk = (string) config('filesystems.invoices_disk', 'local');
        $path = $request->file('file')->store('invoices', $disk);

        $invoice = Invoice::create([
            'file_path'       => $path,
            'status'          => 'processing',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        DispatchInvoiceAuditJob::dispatch($invoice);

        return response()->json($invoice, 202);
    }

    public function show(Invoice $invoice): JsonResponse
    {
        $invoice->load([
            'vendor',
            'purchaseOrder.vendor',
            'purchaseOrder.items',
            'auditRuns' => fn ($q) => $q->with('discrepancies')->latest('id'),
            'latestAuditRun.discrepancies',
        ]);

        $payload = $invoice->toArray();
        $payload['pdf_url'] = url("/api/invoices/{$invoice->id}/file");

        return response()->json($payload);
    }

    public function review(Request $request, Invoice $invoice): JsonResponse
    {
        $data = $request->validate([
            'decision'      => ['required', Rule::in(['approve', 'reject'])],
            'reviewer_name' => [
                'nullable',
                'string',
                'min:2',
                'max:100',
                'regex:/^[\p{L}\p{N}\s\.\-\(\)\']+$/u',
            ],
            'notes'         => ['nullable', 'string', 'max:2000'],
        ], [
            'reviewer_name.regex' => 'Reviewer name may only contain letters, numbers, spaces, dots, hyphens, and parentheses.',
        ]);

        $cleanReviewer = isset($data['reviewer_name']) && trim($data['reviewer_name']) !== ''
            ? trim((string) preg_replace('/\s+/', ' ', $data['reviewer_name']))
            : 'AP Senior Analyst';

        $cleanNotes = null;
        if (isset($data['notes']) && trim($data['notes']) !== '') {
            $stripped = strip_tags($data['notes']);
            $stripped = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $stripped);
            $cleanNotes = trim($stripped) !== '' ? trim($stripped) : null;
        }

        return DB::transaction(function () use ($invoice, $data, $cleanReviewer, $cleanNotes) {
            $locked = Invoice::lockForUpdate()->findOrFail($invoice->id);

            if ($locked->status === 'approved_by_human') {
                return response()->json([
                    'message' => 'Invoice has already been approved by a human operator and is immutable.',
                    'status'  => $locked->status,
                ], 409);
            }

            if ($locked->status === 'processing') {
                return response()->json([
                    'message' => 'Cannot review an invoice while AI audit is still processing.',
                    'status'  => $locked->status,
                ], 409);
            }

            $nextStatus = $data['decision'] === 'approve' ? 'approved_by_human' : 'rejected';

            $locked->update([
                'status'       => $nextStatus,
                'reviewed_by'  => $cleanReviewer,
                'review_notes' => $cleanNotes,
                'reviewed_at'  => now(),
            ]);

            $locked->load([
                'vendor',
                'purchaseOrder.items',
                'latestAuditRun.discrepancies',
            ]);

            return response()->json([
                'status'  => 'reviewed',
                'invoice' => $locked,
            ]);
        });
    }

    public function file(Invoice $invoice): Response
    {
        $diskName = (string) config('filesystems.invoices_disk', 'local');
        $driver = (string) config("filesystems.disks.{$diskName}.driver", 'local');
        $storage = Storage::disk($diskName);

        if ($driver === 's3') {
            $ttlMinutes = max(1, (int) config('filesystems.presigned_ttl_minutes', 15));
            $presignedUrl = $storage->temporaryUrl($invoice->file_path, now()->addMinutes($ttlMinutes));

            return redirect()->away($presignedUrl);
        }

        if (! $storage->exists($invoice->file_path)) {
            return response()->json(['message' => 'Invoice PDF file not found on storage disk.'], 404);
        }

        $filename = ($invoice->invoice_number ?: "invoice-{$invoice->id}") . '.pdf';

        return $storage->response($invoice->file_path, $filename, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
        ]);
    }
}
