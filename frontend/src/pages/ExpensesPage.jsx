import { useCallback, useEffect, useRef, useState } from 'react';
import { Pencil, Plus } from 'lucide-react';
import {
  Badge,
  Button,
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
  Textarea,
} from '../components/ui';
import {
  createExpense,
  fetchExpenseCategories,
  fetchExpenses,
  updateExpense,
} from '../services/financeService';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate } from '../utils/formatters';
import { getTodayDateStr } from '../utils/validators';

const METHOD_OPTIONS = [
  { value: 'cash', label: 'Cash' },
  { value: 'upi', label: 'UPI' },
  { value: 'card', label: 'Card' },
  { value: 'bank_transfer', label: 'Bank Transfer' },
  { value: 'cheque', label: 'Cheque' },
  { value: 'other', label: 'Other' },
];

export default function ExpensesPage() {
  const [expenses, setExpenses] = useState([]);
  const [categories, setCategories] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });

  const [search, setSearch] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const submitLockRef = useRef(false);
  const expenseKeyRef = useRef(null);
  const [form, setForm] = useState({
    expense_category_id: '',
    expense_date: getTodayDateStr(),
    title: '',
    vendor_name: '',
    amount: '',
    gst_amount: '0.00',
    payment_method: 'cash',
    reference_number: '',
    notes: '',
  });

  const addToast = useToastStore((s) => s.addToast);

  const loadCategories = useCallback(async () => {
    try {
      setCategories(await fetchExpenseCategories());
    } catch {
      // Non-blocking
    }
  }, []);

  const loadExpenses = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchExpenses({
        page,
        per_page: 12,
        search: search || undefined,
        expense_category_id: categoryId || undefined,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
      });
      setExpenses(res.items || []);
      setPagination(res.pagination || { page: 1, total_pages: 1, total: 0 });
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [page, search, categoryId, dateFrom, dateTo]);

  useEffect(() => {
    loadCategories();
  }, [loadCategories]);

  useEffect(() => {
    loadExpenses();
  }, [loadExpenses]);

  const openModal = (exp = null) => {
    setEditing(exp);
    setFormError('');
    setForm({
      expense_category_id: exp
        ? String(exp.expense_category_id)
        : categories[0]
          ? String(categories[0].id)
          : '',
      expense_date: exp ? exp.expense_date : getTodayDateStr(),
      title: exp?.title || '',
      vendor_name: exp?.vendor_name || '',
      amount: exp ? String(exp.amount) : '',
      gst_amount: exp ? String(exp.gst_amount) : '0.00',
      payment_method: exp?.payment_method || 'cash',
      reference_number: exp?.reference_number || '',
      notes: exp?.notes || '',
    });
    setModalOpen(true);
  };

  const handleSave = async (e) => {
    e.preventDefault();
    if (submitLockRef.current) return;
    if (!form.title.trim() || !form.expense_category_id || Number(form.amount || 0) <= 0) {
      setFormError('Title, category, and positive amount are required.');
      return;
    }
    submitLockRef.current = true;
    setSaving(true);
    setFormError('');
    const payload = {
      expense_category_id: Number(form.expense_category_id),
      expense_date: form.expense_date,
      title: form.title,
      vendor_name: form.vendor_name || null,
      amount: Number(form.amount).toFixed(2),
      gst_amount: Number(form.gst_amount || 0).toFixed(2),
      payment_method: form.payment_method,
      reference_number: form.reference_number || null,
      notes: form.notes || null,
    };
    try {
      if (editing) {
        await updateExpense(editing.id, payload);
        addToast({ title: 'Expense updated', variant: 'success' });
      } else {
        const { recoveredMessage } = await executeIdempotentRequest({
          keyRef: expenseKeyRef,
          prefix: 'exp',
          fn: (key) => createExpense(payload, key),
          alreadyCommittedMessage: 'This expense was already recorded.',
        });
        addToast({ title: recoveredMessage || 'Expense recorded', variant: 'success' });
      }
      setModalOpen(false);
      loadExpenses();
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    } finally {
      submitLockRef.current = false;
      setSaving(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Expenses"
        description="Track operational expenses by category, vendor, and payment method."
        actions={
          <Button size="md" onClick={() => openModal()}>
            <Plus className="h-4 w-4" />
            Add Expense
          </Button>
        }
      >
        <div className="grid gap-3 md:grid-cols-4">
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
          placeholder="Search title, vendor, #..."
        />
        <Select
          aria-label="Filter by category"
          value={categoryId}
          onChange={(e) => {
            setCategoryId(e.target.value);
            setPage(1);
          }}
          placeholder="All Categories"
          options={categories.map((c) => ({ value: String(c.id), label: c.name }))}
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
          <LoadingSpinner label="Loading expenses..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadExpenses} />
      ) : (
        <div className="space-y-4">
          <Table
            emptyMessage="No expenses recorded yet."
            columns={[
              { key: 'expense_number', header: 'Expense #' },
              { key: 'title', header: 'Title' },
              {
                key: 'category_name',
                header: 'Category',
                render: (r) => <Badge variant="neutral">{r.category_name}</Badge>,
              },
              { key: 'expense_date', header: 'Date', render: (r) => formatDate(r.expense_date) },
              { key: 'payment_method', header: 'Method' },
              {
                key: 'total_amount',
                header: 'Total',
                align: 'right',
                render: (r) => <span className="font-medium">{formatCurrency(r.total_amount)}</span>,
              },
              {
                key: 'actions',
                header: 'Actions',
                align: 'right',
                render: (r) => (
                  <IconButton label="Edit expense" size="sm" onClick={() => openModal(r)}>
                    <Pencil className="h-3.5 w-3.5" />
                  </IconButton>
                ),
              },
            ]}
            data={expenses}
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
        title={editing ? 'Edit Expense' : 'Add Expense'}
        size="md"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setModalOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="expense-form" size="sm" loading={saving}>
              {editing ? 'Save Changes' : 'Record Expense'}
            </Button>
          </>
        }
      >
        <form id="expense-form" onSubmit={handleSave} className="space-y-4">
          {formError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {formError}
            </p>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              label="Title / Description"
              required
              value={form.title}
              onChange={(e) => setForm((f) => ({ ...f, title: e.target.value }))}
            />
            <Select
              label="Category"
              required
              value={form.expense_category_id}
              onChange={(e) => setForm((f) => ({ ...f, expense_category_id: e.target.value }))}
              options={categories.map((c) => ({ value: String(c.id), label: c.name }))}
            />
            <Input
              label="Expense Date"
              type="date"
              required
              max={getTodayDateStr()}
              value={form.expense_date}
              onChange={(e) => setForm((f) => ({ ...f, expense_date: e.target.value }))}
            />
            <Input
              label="Vendor Name"
              value={form.vendor_name}
              onChange={(e) => setForm((f) => ({ ...f, vendor_name: e.target.value }))}
            />
            <Input
              label="Amount"
              type="number"
              step="0.01"
              required
              value={form.amount}
              onChange={(e) => setForm((f) => ({ ...f, amount: e.target.value }))}
            />
            <Input
              label="GST Amount"
              type="number"
              step="0.01"
              value={form.gst_amount}
              onChange={(e) => setForm((f) => ({ ...f, gst_amount: e.target.value }))}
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
    </div>
  );
}
