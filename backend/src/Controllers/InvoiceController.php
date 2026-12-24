<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Services\InvoicePdfService;
use App\Services\InvoiceService;
use App\Services\InvoiceShareService;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class InvoiceController
{
    private InvoiceService $service;
    private InvoicePdfService $pdfService;

    public function __construct(
        ?InvoiceService $service = null,
        ?InvoicePdfService $pdfService = null
    ) {
        $this->service = $service ?? new InvoiceService();
        $this->pdfService = $pdfService ?? new InvoicePdfService();
    }

    public function index(Request $request): void
    {
        $query = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
            'customer_id' => 'nullable|integer|min_value:1',
            'status' => 'nullable|in:all,draft,finalized,cancelled',
            'payment_status' => 'nullable|in:all,unpaid,partial,paid',
            'return_status' => 'nullable|in:all,none,partial,full,returned',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'sort_by' => 'nullable|in:invoice_date,invoice_number,total_amount,created_at',
            'sort_dir' => 'nullable|in:asc,desc,ASC,DESC',
        ]);

        $status = ($query['status'] ?? 'all') === 'all' ? null : $query['status'];
        $paymentStatus = ($query['payment_status'] ?? 'all') === 'all' ? null : $query['payment_status'];
        $returnStatus = ($query['return_status'] ?? 'all') === 'all' ? null : $query['return_status'];

        $result = $this->service->list([
            'page' => $query['page'] ?? 1,
            'per_page' => $query['per_page'] ?? 15,
            'search' => $query['search'] ?? '',
            'customer_id' => $query['customer_id'] ?? null,
            'status' => $status,
            'payment_status' => $paymentStatus,
            'return_status' => $returnStatus,
            'date_from' => $query['date_from'] ?? null,
            'date_to' => $query['date_to'] ?? null,
            'sort_by' => $query['sort_by'] ?? 'invoice_date',
            'sort_dir' => $query['sort_dir'] ?? 'desc',
        ]);

        JsonResponse::success('Invoices retrieved.', $result);
    }

    public function show(Request $request): void
    {
        $id = (int) $request->param('id');
        $invoice = $this->service->getDetail($id);
        JsonResponse::success('Invoice retrieved.', $invoice);
    }

    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'customer_id' => 'nullable|integer|min_value:1',
            'invoice_date' => 'required|date|not_future',
            'due_date' => 'nullable|date',
            'auto_round_off' => 'nullable|boolean',
            'discount_type' => 'nullable|in:none,flat,percent',
            'discount_value' => 'nullable|decimal:2|min_value:0',
            'status' => 'nullable|in:draft,finalized',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array',
        ]);

        $created = $this->service->create($data);
        $this->saveFinalPdf($created);
        JsonResponse::success('Invoice created successfully.', $created, 201);
    }

    public function update(Request $request): void
    {
        $id = (int) $request->param('id');
        $data = Validator::validate($request->all(), [
            'customer_id' => 'nullable|integer|min_value:1',
            'invoice_date' => 'required|date|not_future',
            'due_date' => 'nullable|date',
            'auto_round_off' => 'nullable|boolean',
            'discount_type' => 'nullable|in:none,flat,percent',
            'discount_value' => 'nullable|decimal:2|min_value:0',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array',
        ]);

        $updated = $this->service->updateDraft($id, $data);
        JsonResponse::success('Draft invoice updated successfully.', $updated);
    }

    public function finalize(Request $request): void
    {
        $id = (int) $request->param('id');
        $finalized = $this->service->finalizeDraft($id);
        $this->saveFinalPdf($finalized);
        JsonResponse::success('Invoice finalized and inventory deducted.', $finalized);
    }

    private function saveFinalPdf(array &$invoice): void
    {
        if ($invoice['status'] !== 'finalized') {
            return;
        }
        // The sale has already committed. A PDF error must never trigger a sale retry.
        try {
            $this->pdfService->generateAndStore((int) $invoice['id']);
            $invoice['pdf_saved'] = true;
        } catch (\Throwable) {
            $invoice['pdf_saved'] = false;
        }
    }

    public function refreshPdf(Request $request): void
    {
        $pdf = $this->pdfService->generateAndStore((int) $request->param('id'));
        JsonResponse::success('Invoice PDF saved.', ['filename' => $pdf['filename']]);
    }

    public function shareOptions(Request $request): void
    {
        JsonResponse::success('Sharing preferences retrieved.', (new InvoiceShareService())->options());
    }

    public function prepareShare(Request $request): void
    {
        JsonResponse::success('Invoice ready for sharing.', (new InvoiceShareService())->prepare((int) $request->param('id')));
    }

    public function copySharePdf(Request $request): void
    {
        $copied = (new InvoiceShareService())->copyPdf((int) $request->param('id'));
        JsonResponse::success($copied ? 'PDF copied.' : 'Clipboard unavailable.', ['copied' => $copied]);
    }

    public function cancel(Request $request): void
    {
        $id = (int) $request->param('id');
        $data = Validator::validate($request->all(), [
            'cancel_reason' => 'nullable|string|max:255',
        ]);
        $cancelled = $this->service->cancel($id, $data['cancel_reason'] ?? null);
        JsonResponse::success('Invoice cancelled.', $cancelled);
    }

    public function pdf(Request $request): void
    {
        $id = (int) $request->param('id');
        $download = ($request->query('download', '0') === '1');
        $result = $this->pdfService->generateAndStore($id);

        if (!headers_sent()) {
            header('Content-Type: application/pdf');
            $disposition = $download ? 'attachment' : 'inline';
            header('Content-Disposition: ' . $disposition . '; filename="' . $result['filename'] . '"');
            header('Content-Length: ' . strlen($result['bytes']));
        }
        echo $result['bytes'];
    }

    public function printHtml(Request $request): void
    {
        $id = (int) $request->param('id');
        $html = $this->pdfService->renderHtml($id);

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        echo $html;
    }
}
