import { useCallback, useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { Eye, Pencil, Plus } from 'lucide-react';
import {
  Badge,
  Button,
  Card,
  CardContent,
  Checkbox,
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
  Textarea,
} from '../components/ui';
import {
  createCustomer,
  fetchCustomerDetail,
  fetchCustomers,
  toggleCustomerStatus,
  updateCustomer,
} from '../services/partyService';
import { normalizeApiError } from '../services/api';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate } from '../utils/formatters';

const GSTIN_REGEX = /^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/;
const PHONE_REGEX = /^[0-9+\-\s()]{7,25}$/;

const customerSchema = z.object({
  name: z.string().trim().min(1, 'Customer name is required').max(150),
  phone: z
    .string()
    .trim()
    .refine((v) => v === '' || PHONE_REGEX.test(v), 'Invalid phone number (7-25 chars)')
    .optional(),
  email: z
    .string()
    .trim()
    .refine((v) => v === '' || z.string().email().safeParse(v).success, 'Invalid email address')
    .optional(),
  gstin: z
    .string()
    .trim()
    .refine((v) => v === '' || GSTIN_REGEX.test(v.toUpperCase()), 'Invalid 15-character GSTIN')
    .optional(),
  state_name: z.string().trim().max(100).optional(),
  state_code: z
    .string()
    .trim()
    .refine((v) => v === '' || /^[0-9]{2}$/.test(v), 'State code must be 2 digits')
    .optional(),
  billing_address: z.string().max(1000).optional(),
  shipping_address: z.string().max(1000).optional(),
  notes: z.string().max(1000).optional(),
  is_active: z.boolean().default(true),
});

export default function CustomersPage() {
  const [customers, setCustomers] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [search, setSearch] = useState('');
  const [activeFilter, setActiveFilter] = useState('all');
  const [sortBy, setSortBy] = useState('name');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState(null);
  const [formError, setFormError] = useState('');

  const [detailOpen, setDetailOpen] = useState(false);
  const [detail, setDetail] = useState(null);
  const [detailLoading, setDetailLoading] = useState(false);

  const [deactivateTarget, setDeactivateTarget] = useState(null);
  const [toggling, setToggling] = useState(false);

  const [searchParams, setSearchParams] = useSearchParams();
  const navigate = useNavigate();
  const [returnTo, setReturnTo] = useState('');
  const addToast = useToastStore((s) => s.addToast);

  const {
    register,
    handleSubmit,
    reset,
    formState: { errors, isSubmitting },
  } = useForm({
    resolver: zodResolver(customerSchema),
  });

  const loadCustomers = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchCustomers({
        page,
        per_page: 12,
        search: search || undefined,
        is_active: activeFilter,
        sort_by: sortBy,
      });
      setCustomers(res.items || []);
      setPagination(res.pagination || { page: 1, total_pages: 1, total: 0 });
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [page, search, activeFilter, sortBy]);

  useEffect(() => {
    loadCustomers();
  }, [loadCustomers]);

  const openCreateModal = useCallback((prefillName = '') => {
    setEditing(null);
    setFormError('');
    reset({
      name: typeof prefillName === 'string' ? prefillName : '',
      phone: '',
      email: '',
      gstin: '',
      state_name: '',
      state_code: '',
      billing_address: '',
      shipping_address: '',
      notes: '',
      is_active: true,
    });
    setFormOpen(true);
  }, [reset]);

  useEffect(() => {
    if (searchParams.get('new') === '1') {
      const prefill = searchParams.get('name') || '';
      const ret = searchParams.get('returnTo') || '';
      setReturnTo(ret);
      openCreateModal(prefill);
      setSearchParams({}, { replace: true });
    }
  }, [searchParams, setSearchParams, openCreateModal]);

  const openEditModal = (cust) => {
    setEditing(cust);
    setFormError('');
    reset({
      name: cust.name || '',
      phone: cust.phone || '',
      email: cust.email || '',
      gstin: cust.gstin || '',
      state_name: cust.state_name || '',
      state_code: cust.state_code || '',
      billing_address: cust.billing_address || '',
      shipping_address: cust.shipping_address || '',
      notes: cust.notes || '',
      is_active: Boolean(cust.is_active),
    });
    setFormOpen(true);
  };

  const openDetailModal = async (id) => {
    setDetailOpen(true);
    setDetailLoading(true);
    try {
      const data = await fetchCustomerDetail(id);
      setDetail(data);
    } catch (err) {
      addToast({ title: 'Failed to load customer', description: normalizeApiError(err).message, variant: 'error' });
      setDetailOpen(false);
    } finally {
      setDetailLoading(false);
    }
  };

  const onSubmit = async (values) => {
    setFormError('');
    const payload = {
      name: values.name,
      phone: values.phone || null,
      email: values.email || null,
      gstin: values.gstin ? values.gstin.toUpperCase() : null,
      state_name: values.state_name || null,
      state_code: values.state_code || null,
      billing_address: values.billing_address || null,
      shipping_address: values.shipping_address || null,
      notes: values.notes || null,
      is_active: values.is_active,
    };

    try {
      if (editing) {
        await updateCustomer(editing.id, payload);
        addToast({ title: 'Customer updated', variant: 'success' });
      } else {
        const res = await createCustomer(payload);
        addToast({ title: 'Customer created', variant: 'success' });
        const newId = res?.data?.id;
        if (returnTo === '/billing' && newId) {
          setFormOpen(false);
          setReturnTo('');
          navigate(`/billing?customerId=${newId}`);
          return;
        }
      }
      setFormOpen(false);
      loadCustomers();
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    }
  };

  const handleStatusChange = async (customer, nextActive) => {
    setToggling(true);
    try {
      await toggleCustomerStatus(customer.id, nextActive);
      addToast({
        title: nextActive ? 'Customer activated' : 'Customer deactivated',
        variant: 'info',
      });
      setDeactivateTarget(null);
      loadCustomers();
    } catch (err) {
      addToast({ title: 'Status update failed', description: normalizeApiError(err).message, variant: 'error' });
    } finally {
      setToggling(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Customers"
        description="Manage customer profiles, GSTINs, addresses, and receivable balances."
        actions={
          <Button size="md" onClick={openCreateModal}>
            <Plus className="h-4 w-4" />
            Add Customer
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
          placeholder="Search name, phone, email, GSTIN..."
          className="md:col-span-2"
        />
        <Select
          aria-label="Filter by status"
          value={activeFilter}
          onChange={(e) => {
            setActiveFilter(e.target.value);
            setPage(1);
          }}
          options={[
            { value: 'all', label: 'All Statuses' },
            { value: '1', label: 'Active' },
            { value: '0', label: 'Inactive' },
          ]}
        />
        <Select
          aria-label="Sort customers"
          value={sortBy}
          onChange={(e) => {
            setSortBy(e.target.value);
            setPage(1);
          }}
          options={[
            { value: 'name', label: 'Sort: Name' },
            { value: 'outstanding_balance', label: 'Sort: Outstanding' },
            { value: 'created_at', label: 'Sort: Recently Added' },
          ]}
        />
        </div>
      </PageHeader>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading customers..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadCustomers} />
      ) : (
        <div className="space-y-4">
          <Table
            emptyMessage="No customers found."
            columns={[
              {
                key: 'name',
                header: 'Customer',
                render: (row) => (
                  <div>
                    <p className="font-medium text-[var(--text-primary)]">{row.name}</p>
                    <p className="text-xs text-[var(--text-muted)]">
                      {row.gstin ? `GSTIN: ${row.gstin}` : 'Unregistered'}
                    </p>
                  </div>
                ),
              },
              {
                key: 'contact',
                header: 'Contact',
                render: (row) => (
                  <div className="text-xs">
                    <p className="text-[var(--text-primary)]">{row.phone || '—'}</p>
                    <p className="text-[var(--text-muted)]">{row.email || '—'}</p>
                  </div>
                ),
              },
              {
                key: 'state_name',
                header: 'State',
                render: (row) =>
                  row.state_name
                    ? `${row.state_name}${row.state_code ? ` (${row.state_code})` : ''}`
                    : '—',
              },
              {
                key: 'outstanding_balance',
                header: 'Outstanding',
                align: 'right',
                render: (row) => (
                  <span className="font-medium">
                    {formatCurrency(row.outstanding_balance)}
                  </span>
                ),
              },
              {
                key: 'is_active',
                header: 'Status',
                render: (row) => (
                  <Badge variant={row.is_active ? 'success' : 'neutral'}>
                    {row.is_active ? 'Active' : 'Inactive'}
                  </Badge>
                ),
              },
              {
                key: 'actions',
                header: 'Actions',
                align: 'right',
                render: (row) => (
                  <div className="inline-flex items-center gap-1">
                    <IconButton label="View details" size="sm" onClick={() => openDetailModal(row.id)}>
                      <Eye className="h-3.5 w-3.5" />
                    </IconButton>
                    <IconButton label="Edit customer" size="sm" onClick={() => openEditModal(row)}>
                      <Pencil className="h-3.5 w-3.5" />
                    </IconButton>
                    <Button
                      variant="ghost"
                      size="sm"
                      onClick={() =>
                        row.is_active
                          ? setDeactivateTarget(row)
                          : handleStatusChange(row, true)
                      }
                    >
                      {row.is_active ? 'Deactivate' : 'Activate'}
                    </Button>
                  </div>
                ),
              },
            ]}
            data={customers}
          />

          <Pagination
            page={pagination.page}
            totalPages={pagination.total_pages}
            onPageChange={setPage}
          />
        </div>
      )}

      {/* Create / Edit Modal */}
      <Modal
        open={formOpen}
        onClose={() => setFormOpen(false)}
        title={editing ? 'Edit Customer' : 'Add Customer'}
        size="lg"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setFormOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="customer-form" size="sm" loading={isSubmitting}>
              {editing ? 'Save Changes' : 'Create Customer'}
            </Button>
          </>
        }
      >
        <form id="customer-form" onSubmit={handleSubmit(onSubmit)} className="space-y-4">
          {formError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {formError}
            </p>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label="Customer Name" required error={errors.name?.message} {...register('name')} />
            <Input label="Phone Number" error={errors.phone?.message} {...register('phone')} />
            <Input label="Email" type="email" error={errors.email?.message} {...register('email')} />
            <Input label="GSTIN" placeholder="15-character GSTIN" error={errors.gstin?.message} {...register('gstin')} />
            <Input label="State Name" error={errors.state_name?.message} {...register('state_name')} />
            <Input label="State Code (2 digits)" placeholder="e.g. 27" error={errors.state_code?.message} {...register('state_code')} />
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <Textarea label="Billing Address" rows={2} {...register('billing_address')} />
            <Textarea label="Shipping Address" rows={2} {...register('shipping_address')} />
          </div>
          <Textarea label="Notes" rows={2} {...register('notes')} />
          <Checkbox label="Active Customer" {...register('is_active')} />
        </form>
      </Modal>

      {/* Detail Modal */}
      <Modal
        open={detailOpen}
        onClose={() => setDetailOpen(false)}
        title={detail ? detail.name : 'Customer Details'}
        size="lg"
        footer={
          detail && (
            <>
              <Button
                variant="outline"
                size="sm"
                onClick={() => {
                  setDetailOpen(false);
                  openEditModal(detail);
                }}
              >
                <Pencil className="h-3.5 w-3.5" />
                Edit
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
            <LoadingSpinner label="Loading customer details..." />
          </div>
        ) : (
          <div className="space-y-4">
            <div className="grid gap-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/50 p-4 text-xs sm:grid-cols-3">
              <div>
                <span className="text-[var(--text-muted)]">Phone / Email</span>
                <p className="mt-0.5 font-medium text-[var(--text-primary)]">
                  {detail.phone || '—'} · {detail.email || '—'}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">GSTIN / State</span>
                <p className="mt-0.5 font-medium text-[var(--text-primary)]">
                  {detail.gstin || 'Unregistered'} {detail.state_name ? `· ${detail.state_name}` : ''}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Outstanding Receivable</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {formatCurrency(detail.outstanding_balance)}
                </p>
              </div>
              <div className="sm:col-span-3">
                <span className="text-[var(--text-muted)]">Billing Address: </span>
                <span className="text-[var(--text-primary)]">{detail.billing_address || '—'}</span>
              </div>
            </div>

            <div className="grid gap-4 md:grid-cols-2">
              <Card>
                <CardContent className="p-0">
                  <div className="border-b border-[var(--border-color)] px-4 py-2 text-xs font-semibold">
                    Recent Invoices
                  </div>
                  <Table
                    className="rounded-none border-0"
                    emptyMessage="No invoices recorded."
                    columns={[
                      { key: 'invoice_number', header: 'Invoice #' },
                      { key: 'invoice_date', header: 'Date', render: (r) => formatDate(r.invoice_date) },
                      { key: 'total_amount', header: 'Total', align: 'right', render: (r) => formatCurrency(r.total_amount) },
                    ]}
                    data={detail.recent_invoices || []}
                  />
                </CardContent>
              </Card>

              <Card>
                <CardContent className="p-0">
                  <div className="border-b border-[var(--border-color)] px-4 py-2 text-xs font-semibold">
                    Recent Payments
                  </div>
                  <Table
                    className="rounded-none border-0"
                    emptyMessage="No payments recorded."
                    columns={[
                      { key: 'payment_number', header: 'Payment #' },
                      { key: 'payment_date', header: 'Date', render: (r) => formatDate(r.payment_date) },
                      { key: 'amount', header: 'Amount', align: 'right', render: (r) => formatCurrency(r.amount) },
                    ]}
                    data={detail.recent_payments || []}
                  />
                </CardContent>
              </Card>
            </div>
          </div>
        )}
      </Modal>

      <ConfirmDialog
        open={Boolean(deactivateTarget)}
        onClose={() => setDeactivateTarget(null)}
        onConfirm={() => handleStatusChange(deactivateTarget, false)}
        loading={toggling}
        title="Deactivate Customer"
        message={`Deactivate "${deactivateTarget?.name}"? Historical invoices and payments will be preserved.`}
        confirmLabel="Deactivate"
      />
    </div>
  );
}
