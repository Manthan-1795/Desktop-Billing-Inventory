import { useCallback, useEffect, useState } from 'react';
import { Link, useNavigate } from 'react-router-dom';
import { CheckCircle2, Download, Eye, Pencil, Plus, Printer, XCircle } from 'lucide-react';
import {
  Badge,
  Button,
  Card,
  CardContent,
  ConfirmDialog,
  ErrorState,
  IconButton,
  Input,
  LoadingSpinner,
  Modal,
  PageHeader,
  Pagination,
  SearchInput,
  Select,
  Table,
} from '../components/ui';
import {
  cancelInvoice,
  fetchInvoiceDetail,
  fetchInvoices,
  downloadInvoicePdf,
  finalizeInvoice,
  printInvoiceDocument,
} from '../services/invoiceService';
import { fetchCustomers } from '../services/partyService';
import { normalizeApiError } from '../services/api';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate, formatQuantity } from '../utils/formatters';
import { formatVariantLabel } from '../utils/clothingVariants';

const STATUS_BADGE = {
  finalized: 'success',
  draft: 'warning',
  cancelled: 'danger',
};

const PAY_BADGE = {
  paid: 'success',
  partial: 'warning',
  unpaid: 'danger',
};

const RETURN_BADGE = {
  none: { variant: 'neutral', label: 'No Return' },
  partial: { variant: 'warning', label: 'Partially Returned' },
  full: { variant: 'danger', label: 'Fully Returned' },
};

export default function InvoicesPage() {
  const [invoices, setInvoices] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [customers, setCustomers] = useState([]);

  const [search, setSearch] = useState('');
  const [customerId, setCustomerId] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [paymentStatus, setPaymentStatus] = useState('all');
  const [returnStatus, setReturnStatus] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [detailOpen, setDetailOpen] = useState(false);
  const [detail, setDetail] = useState(null);
  const [detailLoading, setDetailLoading] = useState(false);

  const [actionConfirm, setActionConfirm] = useState(null);
  const [actionLoading, setActionLoading] = useState(false);

  const navigate = useNavigate();
  const addToast = useToastStore((s) => s.addToast);

  const loadCustomers = useCallback(async () => {
    try {
      const res = await fetchCustomers({ page: 1, per_page: 100 });
      setCustomers(res.items || []);
    } catch {
      // Non-blocking
    }
  }, []);

  const loadInvoices = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchInvoices({
        page,
        per_page: 12,
        search: search || undefined,
        customer_id: customerId || undefined,
        status: statusFilter,
        payment_status: paymentStatus,
        return_status: returnStatus,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
      });
      setInvoices(res.items || []);
      setPagination(res.pagination || { page: 1, total_pages: 1, total: 0 });
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [page, search, customerId, statusFilter, paymentStatus, returnStatus, dateFrom, dateTo]);

  useEffect(() => {
    loadCustomers();
  }, [loadCustomers]);

  useEffect(() => {
    loadInvoices();
  }, [loadInvoices]);

  const openDetailModal = async (id) => {
    setDetailOpen(true);
    setDetailLoading(true);
    try {
      const d = await fetchInvoiceDetail(id);
      setDetail(d);
    } catch (err) {
      addToast({ title: 'Failed to load invoice', description: normalizeApiError(err).message, variant: 'error' });
      setDetailOpen(false);
    } finally {
      setDetailLoading(false);
    }
  };

  const handleDownloadPdf = async (inv) => {
    try {
      await downloadInvoicePdf(inv.id, `${inv.invoice_number || `invoice-${inv.id}`}.pdf`);
    } catch (err) {
      addToast({
        title: 'PDF download failed',
        description: err?.normalized?.message || 'Unable to download invoice PDF.',
        variant: 'error',
      });
    }
  };

  const handlePrint = async (id) => {
    const res = await printInvoiceDocument(id);
    if (!res?.success && res?.error) {
      addToast({ title: 'Print failed', description: res.error, variant: 'error' });
    }
  };

  const handleConfirmAction = async () => {
    if (!actionConfirm) return;
    setActionLoading(true);
    try {
      if (actionConfirm.type === 'finalize') {
        await finalizeInvoice(actionConfirm.item.id);
        addToast({ title: 'Invoice finalized and stock deducted', variant: 'success' });
      } else if (actionConfirm.type === 'cancel') {
        await cancelInvoice(actionConfirm.item.id);
        addToast({ title: 'Invoice cancelled', variant: 'info' });
      }
      setActionConfirm(null);
      loadInvoices();
    } catch (err) {
      addToast({ title: 'Action failed', description: normalizeApiError(err).message, variant: 'error' });
      setActionConfirm(null);
    } finally {
      setActionLoading(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Invoices"
        description="Search, review, finalize, download PDF, and print sales invoices."
        actions={
          <Link to="/billing">
            <Button size="md">
              <Plus className="h-4 w-4" />
              New Invoice
            </Button>
          </Link>
        }
      >
        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-7">
        <SearchInput
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
          onClear={() => {
            setSearch('');
            setPage(1);
          }}
          placeholder="Search invoice #, customer..."
        />
        <Select
          aria-label="Filter by customer"
          value={customerId}
          onChange={(e) => {
            setCustomerId(e.target.value);
            setPage(1);
          }}
          placeholder="All Customers"
          options={customers.map((c) => ({ value: String(c.id), label: c.name }))}
        />
        <Select
          aria-label="Filter by status"
          value={statusFilter}
          onChange={(e) => {
            setStatusFilter(e.target.value);
            setPage(1);
          }}
          options={[
            { value: 'all', label: 'All Statuses' },
            { value: 'finalized', label: 'Finalized' },
            { value: 'draft', label: 'Draft' },
            { value: 'cancelled', label: 'Cancelled' },
          ]}
        />
        <Select
          aria-label="Filter by payment status"
          value={paymentStatus}
          onChange={(e) => {
            setPaymentStatus(e.target.value);
            setPage(1);
          }}
          options={[
            { value: 'all', label: 'All Payments' },
            { value: 'unpaid', label: 'Unpaid' },
            { value: 'partial', label: 'Partial' },
            { value: 'paid', label: 'Paid' },
          ]}
        />
        <Select
          aria-label="Filter by return status"
          value={returnStatus}
          onChange={(e) => {
            setReturnStatus(e.target.value);
            setPage(1);
          }}
          options={[
            { value: 'all', label: 'All Returns' },
            { value: 'none', label: 'No Return' },
            { value: 'partial', label: 'Partially Returned' },
            { value: 'full', label: 'Fully Returned' },
            { value: 'returned', label: 'Any Returned' },
          ]}
        />
        <Input
          type="date"
          aria-label="From date"
          value={dateFrom}
          onChange={(e) => {
            setDateFrom(e.target.value);
            setPage(1);
          }}
        />
        <Input
          type="date"
          aria-label="To date"
          value={dateTo}
          onChange={(e) => {
            setDateTo(e.target.value);
            setPage(1);
          }}
        />
        </div>
      </PageHeader>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading invoices..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadInvoices} />
      ) : (
        <div className="space-y-4">
          <Table
            emptyMessage="No invoices found."
            columns={[
              {
                key: 'invoice_number',
                header: 'Invoice #',
                render: (row) => (
                  <span className="font-medium text-[var(--text-primary)]">
                    {row.invoice_number}
                  </span>
                ),
              },
              { key: 'customer_name', header: 'Customer' },
              {
                key: 'invoice_date',
                header: 'Date',
                render: (row) => formatDate(row.invoice_date),
              },
              {
                key: 'gst_amount',
                header: 'GST',
                align: 'right',
                render: (row) => formatCurrency(row.gst_amount),
              },
              {
                key: 'total_amount',
                header: 'Grand Total',
                align: 'right',
                render: (row) => (
                  <div>
                    <span className="font-medium">{formatCurrency(row.total_amount)}</span>
                    {Number(row.returned_amount || 0) > 0 && (
                      <div className="text-[11px] text-amber-600 dark:text-amber-400">
                        Ret: -{formatCurrency(row.returned_amount)} · Net: {formatCurrency(row.net_total_amount)}
                      </div>
                    )}
                  </div>
                ),
              },
              {
                key: 'balance_amount',
                header: 'Balance',
                align: 'right',
                render: (row) => formatCurrency(row.balance_amount),
              },
              {
                key: 'status',
                header: 'Status',
                render: (row) => {
                  const retMeta = RETURN_BADGE[row.return_status || 'none'] || RETURN_BADGE.none;
                  return (
                    <div className="flex flex-col items-start gap-1">
                      <div className="flex flex-wrap items-center gap-1">
                        <Badge variant={STATUS_BADGE[row.status] || 'neutral'}>{row.status}</Badge>
                        {row.status === 'finalized' && (
                          <Badge variant={PAY_BADGE[row.payment_status] || 'neutral'}>
                            {row.payment_status}
                          </Badge>
                        )}
                      </div>
                      {row.status === 'finalized' && (
                        <Badge variant={retMeta.variant}>{retMeta.label}</Badge>
                      )}
                    </div>
                  );
                },
              },
              {
                key: 'actions',
                header: 'Actions',
                align: 'right',
                render: (row) => (
                  <div className="inline-flex items-center gap-1">
                    <IconButton label="View invoice" size="sm" onClick={() => openDetailModal(row.id)}>
                      <Eye className="h-3.5 w-3.5" />
                    </IconButton>
                    <IconButton label="Download PDF" size="sm" onClick={() => handleDownloadPdf(row)}>
                      <Download className="h-3.5 w-3.5" />
                    </IconButton>
                    <IconButton label="Print invoice" size="sm" onClick={() => handlePrint(row.id)}>
                      <Printer className="h-3.5 w-3.5" />
                    </IconButton>
                    {row.status === 'draft' && (
                      <>
                        <IconButton
                          label="Edit draft"
                          size="sm"
                          onClick={() => navigate(`/billing?draft=${row.id}`)}
                        >
                          <Pencil className="h-3.5 w-3.5" />
                        </IconButton>
                        <IconButton
                          label="Finalize invoice"
                          size="sm"
                          onClick={() => setActionConfirm({ type: 'finalize', item: row })}
                        >
                          <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" />
                        </IconButton>
                      </>
                    )}
                    {row.status !== 'cancelled' && (
                      <IconButton
                        label="Cancel invoice"
                        size="sm"
                        onClick={() => setActionConfirm({ type: 'cancel', item: row })}
                      >
                        <XCircle className="h-3.5 w-3.5 text-rose-500" />
                      </IconButton>
                    )}
                  </div>
                ),
              },
            ]}
            data={invoices}
          />

          <Pagination
            page={pagination.page}
            totalPages={pagination.total_pages}
            onPageChange={setPage}
          />
        </div>
      )}

      {/* Invoice Detail Modal */}
      <Modal
        open={detailOpen}
        onClose={() => setDetailOpen(false)}
        title={detail ? `Invoice ${detail.invoice_number}` : 'Invoice Details'}
        size="xl"
        footer={
          detail && (
            <>
              <Button variant="outline" size="sm" onClick={() => handleDownloadPdf(detail)}>
                <Download className="h-3.5 w-3.5" />
                Download PDF
              </Button>
              <Button variant="outline" size="sm" onClick={() => handlePrint(detail.id)}>
                <Printer className="h-3.5 w-3.5" />
                Print A5
              </Button>
              <Button size="sm" onClick={() => setDetailOpen(false)}>
                Close
              </Button>
            </>
          )
        }
      >
        {detailLoading || !detail ? (
          <div className="py-8 text-center">
            <LoadingSpinner label="Loading invoice details..." />
          </div>
        ) : (
          <div className="space-y-4">
            <div className="grid gap-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/50 p-4 text-xs sm:grid-cols-4">
              <div>
                <span className="text-[var(--text-muted)]">Customer (Snapshot)</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {detail.customer_name_snapshot}
                </p>
                <p className="text-[var(--text-muted)]">
                  {detail.customer_gstin_snapshot || 'Unregistered'}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Invoice Date</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {formatDate(detail.invoice_date)}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Status &amp; Return</span>
                <div className="mt-0.5 flex flex-wrap gap-1">
                  <Badge variant={STATUS_BADGE[detail.status] || 'neutral'}>{detail.status}</Badge>
                  {detail.status === 'finalized' && (
                    <Badge variant={(RETURN_BADGE[detail.return_status || 'none'] || RETURN_BADGE.none).variant}>
                      {(RETURN_BADGE[detail.return_status || 'none'] || RETURN_BADGE.none).label}
                    </Badge>
                  )}
                </div>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Grand Total / Paid</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {formatCurrency(detail.total_amount)} / {formatCurrency(detail.paid_amount)}
                </p>
              </div>
            </div>

            <Table
              columns={[
                { key: 'product_name', header: 'Item' },
                {
                  key: 'variant',
                  header: 'Size / Colour',
                  render: (r) => formatVariantLabel(r.size_snapshot, r.colour_snapshot) || 'Default',
                },
                { key: 'hsn_code', header: 'HSN', render: (r) => r.hsn_code || '—' },
                { key: 'quantity', header: 'Qty', align: 'right', render: (r) => `${formatQuantity(r.quantity)} ${r.unit_short_name}` },
                { key: 'returned_quantity', header: 'Returned', align: 'right', render: (r) => `${formatQuantity(r.returned_quantity || 0)} ${r.unit_short_name}` },
                { key: 'unit_price', header: 'Rate', align: 'right', render: (r) => formatCurrency(r.unit_price) },
                { key: 'taxable_amount', header: 'Taxable', align: 'right', render: (r) => formatCurrency(r.taxable_amount) },
                { key: 'gst_rate', header: 'GST%', align: 'right', render: (r) => `${Number(r.gst_rate)}%` },
                { key: 'line_total', header: 'Total', align: 'right', render: (r) => formatCurrency(r.line_total) },
              ]}
              data={detail.items || []}
            />

            <Card>
              <CardContent className="grid gap-2 text-xs sm:grid-cols-4">
                <div>
                  <span className="text-[var(--text-muted)]">Subtotal: </span>
                  <strong>{formatCurrency(detail.subtotal)}</strong>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Discount: </span>
                  <strong>-{formatCurrency(detail.discount_amount)}</strong>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">GST: </span>
                  <strong>
                    {formatCurrency(
                      Number(detail.cgst_amount) + Number(detail.sgst_amount) + Number(detail.igst_amount)
                    )}
                  </strong>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Round Off: </span>
                  <strong>{formatCurrency(detail.round_off)}</strong>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Balance Due: </span>
                  <strong>{formatCurrency(detail.balance_amount)}</strong>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Total Returned: </span>
                  <strong>{formatCurrency(detail.returned_amount || 0)}</strong>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Net Sale: </span>
                  <strong>{formatCurrency(detail.net_total_amount ?? detail.total_amount)}</strong>
                </div>
                {detail.due_date && (
                  <div>
                    <span className="text-[var(--text-muted)]">Due Date: </span>
                    <strong>{formatDate(detail.due_date)}</strong>
                  </div>
                )}
              </CardContent>
            </Card>

            <Card>
              <CardContent className="space-y-2">
                <div className="text-xs font-semibold text-[var(--text-primary)]">
                  Payments &amp; Payment Method
                </div>
                {(detail.payments || []).length === 0 ? (
                  <p className="text-xs text-[var(--text-muted)]">
                    No payments recorded yet (Payment Status: {detail.payment_status || 'unpaid'}).
                  </p>
                ) : (
                  <Table
                    columns={[
                      { key: 'payment_date', header: 'Date', render: (p) => formatDate(p.payment_date) },
                      {
                        key: 'payment_method',
                        header: 'Method',
                        render: (p) => (
                          <span className="font-medium uppercase">{p.payment_method}</span>
                        ),
                      },
                      { key: 'reference_number', header: 'Reference', render: (p) => p.reference_number || '—' },
                      { key: 'amount', header: 'Amount', align: 'right', render: (p) => formatCurrency(p.amount) },
                      {
                        key: 'status',
                        header: 'Status',
                        render: (p) => (
                          <Badge variant={p.status === 'completed' ? 'success' : 'neutral'}>
                            {p.status}
                          </Badge>
                        ),
                      },
                    ]}
                    data={detail.payments || []}
                  />
                )}
              </CardContent>
            </Card>

            <Card>
              <CardContent className="space-y-2">
                <div className="text-xs font-semibold text-[var(--text-primary)]">
                  Sales Returns ({(detail.sales_returns || []).length})
                </div>
                {(detail.sales_returns || []).length === 0 ? (
                  <p className="text-xs text-[var(--text-muted)]">
                    No sales returns recorded against this invoice.
                  </p>
                ) : (
                  <div className="space-y-2">
                    {(detail.sales_returns || []).map((sr) => (
                      <div
                        key={sr.id}
                        className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/40 p-2.5 text-xs"
                      >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                          <span className="font-semibold text-[var(--text-primary)]">
                            {sr.return_number} · {formatDate(sr.return_date)}
                          </span>
                          <span className="font-semibold text-amber-600 dark:text-amber-400">
                            Returned: {formatCurrency(sr.total_amount)} ({sr.refund_method || 'credit_note'})
                          </span>
                        </div>
                        {sr.reason && (
                          <p className="mt-0.5 text-[11px] text-[var(--text-muted)]">Reason: {sr.reason}</p>
                        )}
                        <div className="mt-1.5 space-y-0.5 text-[11px] text-[var(--text-secondary)]">
                          {(sr.items || []).map((sri) => (
                            <div key={sri.id} className="flex justify-between">
                              <span>
                                {sri.product_name}
                                {formatVariantLabel(sri.size_snapshot, sri.colour_snapshot)
                                  ? ` (${formatVariantLabel(sri.size_snapshot, sri.colour_snapshot)})`
                                  : ''}
                              </span>
                              <span>
                                {formatQuantity(sri.quantity)} {sri.unit_short_name || 'pcs'} · {formatCurrency(sri.line_total)}
                              </span>
                            </div>
                          ))}
                        </div>
                      </div>
                    ))}
                  </div>
                )}
              </CardContent>
            </Card>
          </div>
        )}
      </Modal>

      <ConfirmDialog
        open={Boolean(actionConfirm)}
        onClose={() => setActionConfirm(null)}
        onConfirm={handleConfirmAction}
        loading={actionLoading}
        variant={actionConfirm?.type === 'cancel' ? 'danger' : 'primary'}
        title={actionConfirm?.type === 'finalize' ? 'Finalize Invoice' : 'Cancel Invoice'}
        message={
          actionConfirm?.type === 'finalize'
            ? `Finalize "${actionConfirm?.item?.invoice_number}"? This assigns a sequential invoice number and deducts stock.`
            : `Cancel "${actionConfirm?.item?.invoice_number}"? If finalized, stock will be restored via a traceable movement.`
        }
        confirmLabel={actionConfirm?.type === 'finalize' ? 'Finalize' : 'Cancel Invoice'}
      />
    </div>
  );
}
