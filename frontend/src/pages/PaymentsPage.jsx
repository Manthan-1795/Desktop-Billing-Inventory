import { useCallback, useEffect, useRef, useState } from 'react';
import { Plus, RotateCcw } from 'lucide-react';
import {
  Badge,
  Button,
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
  Tabs,
  Textarea,
} from '../components/ui';
import {
  fetchCustomerPayments,
  fetchSupplierPayments,
  recordCustomerPayment,
  recordSupplierPayment,
  reverseCustomerPayment,
  reverseSupplierPayment,
} from '../services/financeService';
import { fetchInvoices } from '../services/invoiceService';
import { fetchPurchases } from '../services/purchaseService';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate } from '../utils/formatters';
import { getTodayDateStr, isNotFutureDate } from '../utils/validators';

const METHOD_OPTIONS = [
  { value: 'cash', label: 'Cash' },
  { value: 'upi', label: 'UPI' },
  { value: 'card', label: 'Card' },
  { value: 'bank_transfer', label: 'Bank Transfer' },
  { value: 'cheque', label: 'Cheque' },
  { value: 'other', label: 'Other' },
];

export default function PaymentsPage() {
  const [tab, setTab] = useState('customer');
  const [rows, setRows] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [search, setSearch] = useState('');
  const [method, setMethod] = useState('all');
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [invoices, setInvoices] = useState([]);
  const [purchases, setPurchases] = useState([]);
  const [modalOpen, setModalOpen] = useState(false);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const submitLockRef = useRef(false);
  const paymentKeyRef = useRef(null);
  const [form, setForm] = useState({
    target_id: '',
    payment_date: getTodayDateStr(),
    amount: '',
    payment_method: 'cash',
    reference_number: '',
    notes: '',
  });

  const [reverseTarget, setReverseTarget] = useState(null);
  const [reversing, setReversing] = useState(false);
  const addToast = useToastStore((s) => s.addToast);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = {
        page,
        per_page: 12,
        search: search || undefined,
        payment_method: method,
      };
      const res =
        tab === 'customer'
          ? await fetchCustomerPayments(params)
          : await fetchSupplierPayments(params);
      setRows(res.items || []);
      setPagination(res.pagination || { page: 1, total_pages: 1, total: 0 });
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [tab, page, search, method]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const openModal = async () => {
    setFormError('');
    try {
      if (tab === 'customer') {
        const invRes = await fetchInvoices({ page: 1, per_page: 100, status: 'finalized' });
        const unpaid = (invRes.items || []).filter((i) => Number(i.balance_amount) > 0);
        setInvoices(unpaid);
        setForm({
          target_id: unpaid[0] ? String(unpaid[0].id) : '',
          payment_date: getTodayDateStr(),
          amount: unpaid[0] ? String(unpaid[0].balance_amount) : '',
          payment_method: 'cash',
          reference_number: '',
          notes: '',
        });
      } else {
        const purRes = await fetchPurchases({ page: 1, per_page: 100, status: 'received' });
        const unpaid = (purRes.items || []).filter((p) => Number(p.balance_amount) > 0);
        setPurchases(unpaid);
        setForm({
          target_id: unpaid[0] ? String(unpaid[0].id) : '',
          payment_date: getTodayDateStr(),
          amount: unpaid[0] ? String(unpaid[0].balance_amount) : '',
          payment_method: 'bank_transfer',
          reference_number: '',
          notes: '',
        });
      }
      setModalOpen(true);
    } catch (err) {
      addToast({ title: 'Unable to load open documents', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const handleSave = async (e) => {
    e.preventDefault();
    if (submitLockRef.current) return;
    if (!form.target_id || Number(form.amount || 0) <= 0) {
      setFormError('Select a document and enter a positive payment amount.');
      return;
    }
    submitLockRef.current = true;
    setSaving(true);
    setFormError('');
    try {
      if (tab === 'customer') {
        const { recoveredMessage } = await executeIdempotentRequest({
          keyRef: paymentKeyRef,
          prefix: 'cpay',
          fn: (key) =>
            recordCustomerPayment(
              {
                invoice_id: Number(form.target_id),
                payment_date: form.payment_date,
                amount: Number(form.amount).toFixed(2),
                payment_method: form.payment_method,
                reference_number: form.reference_number || null,
                notes: form.notes || null,
              },
              key
            ),
          alreadyCommittedMessage: 'This payment was already recorded.',
        });
        addToast({ title: recoveredMessage || 'Payment recorded', variant: 'success' });
      } else {
        const { recoveredMessage } = await executeIdempotentRequest({
          keyRef: paymentKeyRef,
          prefix: 'spay',
          fn: (key) =>
            recordSupplierPayment(
              {
                purchase_id: Number(form.target_id),
                payment_date: form.payment_date,
                amount: Number(form.amount).toFixed(2),
                payment_method: form.payment_method,
                reference_number: form.reference_number || null,
                notes: form.notes || null,
              },
              key
            ),
          alreadyCommittedMessage: 'This payment was already recorded.',
        });
        addToast({ title: recoveredMessage || 'Payment recorded', variant: 'success' });
      }
      setModalOpen(false);
      loadData();
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    } finally {
      submitLockRef.current = false;
      setSaving(false);
    }
  };

  const handleReverse = async () => {
    if (!reverseTarget) return;
    setReversing(true);
    try {
      if (tab === 'customer') {
        await reverseCustomerPayment(reverseTarget.id);
      } else {
        await reverseSupplierPayment(reverseTarget.id);
      }
      addToast({ title: 'Payment reversed', variant: 'info' });
      setReverseTarget(null);
      loadData();
    } catch (err) {
      addToast({ title: 'Reversal failed', description: normalizeApiError(err).message, variant: 'error' });
      setReverseTarget(null);
    } finally {
      setReversing(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Payments"
        description="Record and track customer receipts and supplier payments."
        actions={
          <Button size="md" onClick={openModal}>
            <Plus className="h-4 w-4" />
            {tab === 'customer' ? 'Record Customer Payment' : 'Record Supplier Payment'}
          </Button>
        }
      >
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <Tabs
          activeTab={tab}
          onChange={(t) => {
            setTab(t);
            setPage(1);
          }}
          tabs={[
            { id: 'customer', label: 'Customer Payments' },
            { id: 'supplier', label: 'Supplier Payments' },
          ]}
        />
        <div className="flex gap-2">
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
            placeholder="Search payment #, ref, party..."
            className="w-56"
          />
          <Select
            aria-label="Filter by method"
            value={method}
            onChange={(e) => {
              setMethod(e.target.value);
              setPage(1);
            }}
            options={[{ value: 'all', label: 'All Methods' }, ...METHOD_OPTIONS]}
          />
        </div>
        </div>
      </PageHeader>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading payments..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadData} />
      ) : (
        <div className="space-y-4">
          <Table
            emptyMessage="No payments recorded yet."
            columns={[
              { key: 'payment_number', header: 'Payment #' },
              {
                key: 'party',
                header: tab === 'customer' ? 'Customer' : 'Supplier',
                render: (r) => (tab === 'customer' ? r.customer_name : r.supplier_name),
              },
              {
                key: 'doc',
                header: tab === 'customer' ? 'Invoice #' : 'Purchase #',
                render: (r) => (tab === 'customer' ? r.invoice_number : r.purchase_number || '—'),
              },
              { key: 'payment_date', header: 'Date', render: (r) => formatDate(r.payment_date) },
              { key: 'payment_method', header: 'Method' },
              {
                key: 'amount',
                header: 'Amount',
                align: 'right',
                render: (r) => <span className="font-medium">{formatCurrency(r.amount)}</span>,
              },
              {
                key: 'status',
                header: 'Status',
                render: (r) => (
                  <Badge variant={r.status === 'completed' ? 'success' : 'danger'}>
                    {r.status}
                  </Badge>
                ),
              },
              {
                key: 'actions',
                header: 'Actions',
                align: 'right',
                render: (r) =>
                  r.status === 'completed' ? (
                    <IconButton
                      label="Reverse payment"
                      size="sm"
                      onClick={() => setReverseTarget(r)}
                    >
                      <RotateCcw className="h-3.5 w-3.5 text-rose-500" />
                    </IconButton>
                  ) : null,
              },
            ]}
            data={rows}
          />
          <Pagination
            page={pagination.page}
            totalPages={pagination.total_pages}
            onPageChange={setPage}
          />
        </div>
      )}

      <Modal
        open={modalOpen}
        onClose={() => setModalOpen(false)}
        title={tab === 'customer' ? 'Record Customer Payment' : 'Record Supplier Payment'}
        size="md"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setModalOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="payment-form" size="sm" loading={saving}>
              Save Payment
            </Button>
          </>
        }
      >
        <form id="payment-form" onSubmit={handleSave} className="space-y-4">
          {formError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {formError}
            </p>
          )}
          <Select
            label={tab === 'customer' ? 'Finalized Invoice' : 'Received Purchase'}
            required
            value={form.target_id}
            onChange={(e) => {
              const id = e.target.value;
              const list = tab === 'customer' ? invoices : purchases;
              const found = list.find((x) => String(x.id) === String(id));
              setForm((f) => ({
                ...f,
                target_id: id,
                amount: found ? String(found.balance_amount) : f.amount,
              }));
            }}
            placeholder={
              tab === 'customer' ? 'Select unpaid/partial invoice' : 'Select unpaid/partial purchase'
            }
            options={(tab === 'customer' ? invoices : purchases).map((d) => ({
              value: String(d.id),
              label:
                tab === 'customer'
                  ? `${d.invoice_number} — ${d.customer_name} (Bal: ${formatCurrency(d.balance_amount)})`
                  : `${d.purchase_number} — ${d.supplier_name} (Bal: ${formatCurrency(d.balance_amount)})`,
            }))}
          />
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              label="Payment Date"
              type="date"
              required
              max={getTodayDateStr()}
              value={form.payment_date}
              onChange={(e) => setForm((f) => ({ ...f, payment_date: e.target.value }))}
            />
            <Input
              label="Amount"
              type="number"
              step="0.01"
              required
              value={form.amount}
              onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))}
            />
            <Select
              label="Payment Method"
              required
              value={form.payment_method}
              onChange={(e) => setForm((f) => ({ ...f, payment_method: e.target.value }))}
              options={METHOD_OPTIONS}
            />
            <Input
              label="Reference #"
              value={form.reference_number}
              onChange={(e) => setForm((f) => ({ ...f, reference_number: e.target.value }))}
            />
          </div>
          <Textarea
            label="Notes"
            rows={2}
            value={form.notes}
            onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))}
          />
        </form>
      </Modal>

      <ConfirmDialog
        open={Boolean(reverseTarget)}
        onClose={() => setReverseTarget(null)}
        onConfirm={handleReverse}
        loading={reversing}
        title="Reverse Payment"
        message={`Reverse payment "${reverseTarget?.payment_number}" (${formatCurrency(reverseTarget?.amount)})? The outstanding balance will be restored.`}
        confirmLabel="Reverse Payment"
      />
    </div>
  );
}
