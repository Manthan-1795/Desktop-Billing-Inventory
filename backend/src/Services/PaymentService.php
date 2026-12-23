<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Database;
use App\Exceptions\ConflictException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Models\InvoiceRepository;
use App\Models\PaymentRepository;
use App\Models\PurchaseRepository;
use PDO;

final class PaymentService
{
    private PaymentRepository $payments;
    private InvoiceRepository $invoices;
    private PurchaseRepository $purchases;

    public function __construct(
        ?PaymentRepository $payments = null,
        ?InvoiceRepository $invoices = null,
        ?PurchaseRepository $purchases = null
    ) {
        $this->payments = $payments ?? new PaymentRepository();
        $this->invoices = $invoices ?? new InvoiceRepository();
        $this->purchases = $purchases ?? new PurchaseRepository();
    }

    public function listCustomerPayments(array $filters): array
    {
        return $this->payments->paginateCustomerPayments($filters);
    }

    public function getCustomerPayment(int $id): array
    {
        $payment = $this->payments->findCustomerPaymentById($id);
        if ($payment === null) {
            throw new NotFoundException('Payment not found.');
        }
        return $payment;
    }

    public function recordCustomerPayment(array $data): array
    {
        $invoiceId = (int) $data['invoice_id'];
        $amountPaise = $this->toPaise($data['amount']);
        if ($amountPaise <= 0) {
            throw new ValidationException(['amount' => ['Payment amount must be greater than zero.']]);
        }

        $paymentId = Database::transaction(function (PDO $pdo) use ($data, $invoiceId, $amountPaise): int {
            $invoice = $this->invoices->findByIdForUpdate($invoiceId);
            if ($invoice === null) {
                throw new ValidationException(['invoice_id' => ['Selected invoice does not exist.']]);
            }
            if ($invoice['status'] !== 'finalized') {
                throw new ValidationException(['invoice_id' => ['Payments can only be recorded against finalized invoices.']]);
            }
            if ((string) $data['payment_date'] < (string) $invoice['invoice_date']) {
                throw new ValidationException([
                    'payment_date' => ["Payment date cannot be earlier than the invoice date ({$invoice['invoice_date']})."],
                ]);
            }

            $totalPaise = $this->toPaise($invoice['total_amount']);
            $paidPaise = $this->toPaise($this->payments->getCompletedInvoicePaymentsSum($invoiceId));
            $returnedPaise = $this->toPaise($this->payments->getCompletedSalesReturnsSum($invoiceId));
            $remainingPaise = max(0, $totalPaise - $paidPaise - $returnedPaise);

            if ($amountPaise > $remainingPaise) {
                throw new ValidationException([
                    'amount' => [
                        sprintf(
                            'Payment amount (%s) exceeds remaining invoice balance (%s).',
                            $this->fromPaise($amountPaise),
                            $this->fromPaise($remainingPaise)
                        ),
                    ],
                ]);
            }

            $pid = $this->payments->insertCustomerPayment([
                'invoice_id' => $invoiceId,
                'customer_id' => $invoice['customer_id'] !== null ? (int) $invoice['customer_id'] : null,
                'payment_number' => 'PAY-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2))),
                'payment_date' => $data['payment_date'],
                'amount' => $this->fromPaise($amountPaise),
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->recalculateInvoiceBalance($invoiceId, $totalPaise);
            return $pid;
        });

        $created = $this->getCustomerPayment($paymentId);
        AuditService::log(
            'payment.recorded',
            'payment',
            $paymentId,
            "Customer payment {$created['payment_number']} recorded (₹{$created['amount']} via {$created['payment_method']})",
            null,
            ['invoice_id' => $created['invoice_id'], 'amount' => $created['amount'], 'payment_method' => $created['payment_method']]
        );
        return $created;
    }

    public function reverseCustomerPayment(int $id): array
    {
        Database::transaction(function (PDO $pdo) use ($id): void {
            $payment = $this->payments->findCustomerPaymentForUpdate($id);
            if ($payment === null) {
                throw new NotFoundException('Payment not found.');
            }
            if ($payment['status'] === 'reversed') {
                throw new ConflictException('Payment has already been reversed.');
            }

            $invoiceId = (int) $payment['invoice_id'];
            $invoice = $this->invoices->findByIdForUpdate($invoiceId);

            $this->payments->markCustomerPaymentReversed($id);

            if ($invoice !== null) {
                $this->recalculateInvoiceBalance($invoiceId, $this->toPaise($invoice['total_amount']));
            }
        });

        $ret = $this->getCustomerPayment($id);
        AuditService::log(
            'payment.reversed',
            'payment',
            $id,
            "Customer payment {$ret['payment_number']} reversed (₹{$ret['amount']})",
            ['status' => 'completed'],
            ['status' => 'reversed']
        );
        return $ret;
    }

    public function listSupplierPayments(array $filters): array
    {
        return $this->payments->paginateSupplierPayments($filters);
    }

    public function getSupplierPayment(int $id): array
    {
        $payment = $this->payments->findSupplierPaymentById($id);
        if ($payment === null) {
            throw new NotFoundException('Supplier payment not found.');
        }
        return $payment;
    }

    public function recordSupplierPayment(array $data): array
    {
        $purchaseId = (int) $data['purchase_id'];
        $amountPaise = $this->toPaise($data['amount']);
        if ($amountPaise <= 0) {
            throw new ValidationException(['amount' => ['Payment amount must be greater than zero.']]);
        }

        $paymentId = Database::transaction(function (PDO $pdo) use ($data, $purchaseId, $amountPaise): int {
            $purchase = $this->purchases->findByIdForUpdate($purchaseId);
            if ($purchase === null) {
                throw new ValidationException(['purchase_id' => ['Selected purchase does not exist.']]);
            }
            if ($purchase['status'] !== 'received') {
                throw new ValidationException(['purchase_id' => ['Payments can only be recorded against received purchases.']]);
            }
            if ((string) $data['payment_date'] < (string) $purchase['purchase_date']) {
                throw new ValidationException([
                    'payment_date' => ["Payment date cannot be earlier than the purchase date ({$purchase['purchase_date']})."],
                ]);
            }

            $totalPaise = $this->toPaise($purchase['total_amount']);
            $paidPaise = $this->toPaise($this->payments->getCompletedPurchasePaymentsSum($purchaseId));
            $returnedPaise = $this->toPaise($this->payments->getCompletedPurchaseReturnsSum($purchaseId));
            $remainingPaise = max(0, $totalPaise - $paidPaise - $returnedPaise);

            if ($amountPaise > $remainingPaise) {
                throw new ValidationException([
                    'amount' => [
                        sprintf(
                            'Payment amount (%s) exceeds remaining purchase balance (%s).',
                            $this->fromPaise($amountPaise),
                            $this->fromPaise($remainingPaise)
                        ),
                    ],
                ]);
            }

            $pid = $this->payments->insertSupplierPayment([
                'supplier_id' => (int) $purchase['supplier_id'],
                'purchase_id' => $purchaseId,
                'payment_number' => 'SPAY-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2))),
                'payment_date' => $data['payment_date'],
                'amount' => $this->fromPaise($amountPaise),
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->recalculatePurchaseBalance($purchaseId, $totalPaise);
            return $pid;
        });

        return $this->getSupplierPayment($paymentId);
    }

    public function reverseSupplierPayment(int $id): array
    {
        Database::transaction(function (PDO $pdo) use ($id): void {
            $payment = $this->payments->findSupplierPaymentForUpdate($id);
            if ($payment === null) {
                throw new NotFoundException('Supplier payment not found.');
            }
            if ($payment['status'] === 'reversed') {
                throw new ConflictException('Supplier payment has already been reversed.');
            }

            $purchaseId = $payment['purchase_id'] !== null ? (int) $payment['purchase_id'] : null;
            $purchase = $purchaseId !== null ? $this->purchases->findByIdForUpdate($purchaseId) : null;

            $this->payments->markSupplierPaymentReversed($id);

            if ($purchase !== null && $purchaseId !== null) {
                $this->recalculatePurchaseBalance($purchaseId, $this->toPaise($purchase['total_amount']));
            }
        });

        return $this->getSupplierPayment($id);
    }

    public function recalculateInvoiceBalance(int $invoiceId, int $totalPaise): void
    {
        $paidPaise = $this->toPaise($this->payments->getCompletedInvoicePaymentsSum($invoiceId));
        $returnedPaise = $this->toPaise($this->payments->getCompletedSalesReturnsSum($invoiceId));
        $balancePaise = max(0, $totalPaise - $paidPaise - $returnedPaise);

        $status = 'unpaid';
        if ($balancePaise === 0) {
            $status = 'paid';
        } elseif ($paidPaise > 0 || $returnedPaise > 0) {
            $status = 'partial';
        }

        $this->payments->syncInvoicePaymentState(
            $invoiceId,
            $this->fromPaise($paidPaise),
            $this->fromPaise($balancePaise),
            $status
        );
    }

    public function recalculatePurchaseBalance(int $purchaseId, int $totalPaise): void
    {
        $paidPaise = $this->toPaise($this->payments->getCompletedPurchasePaymentsSum($purchaseId));
        $returnedPaise = $this->toPaise($this->payments->getCompletedPurchaseReturnsSum($purchaseId));
        $balancePaise = max(0, $totalPaise - $paidPaise - $returnedPaise);

        $status = 'unpaid';
        if ($balancePaise === 0) {
            $status = 'paid';
        } elseif ($paidPaise > 0 || $returnedPaise > 0) {
            $status = 'partial';
        }

        $this->payments->syncPurchasePaymentState(
            $purchaseId,
            $this->fromPaise($paidPaise),
            $this->fromPaise($balancePaise),
            $status
        );
    }

    private function toPaise(string|float|int $value): int
    {
        return (int) round(((float) $value) * 100, 0, PHP_ROUND_HALF_UP);
    }

    private function fromPaise(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs = abs($paise);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }
}
