<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\DispatchInvoiceAuditJob;
use App\Models\Invoice;
use App\Rules\PdfMagicBytes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class InvoiceController extends Controller
{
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
}
