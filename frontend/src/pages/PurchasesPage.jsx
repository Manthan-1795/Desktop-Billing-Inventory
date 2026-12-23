import { useCallback, useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { CheckCircle2, Eye, Pencil, Plus, Search, Trash2, X, XCircle } from 'lucide-react';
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
  ProductSearchSelect,
  ProductThumbnail,
  SearchInput,
  Select,
  Table,
  Textarea,
} from '../components/ui';
import {
  cancelPurchase,
  createPurchase,
  fetchPurchaseDetail,
  fetchPurchases,
  receivePurchase,
  updatePurchaseDraft,
} from '../services/purchaseService';
import { fetchSuppliers } from '../services/partyService';
import { fetchProducts } from '../services/inventoryService';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate, formatDateTime, formatQuantity } from '../utils/formatters';
import { getTodayDateStr, isNotFutureDate, isValidDateStr } from '../utils/validators';
import { formatVariantLabel, getColourHex } from '../utils/clothingVariants';

const STATUS_BADGE = {
  received: 'success',
  draft: 'warning',
  cancelled: 'danger',
};

function computePreviewTotals(items, supplyType, isTaxInclusive) {
  let subtotal = 0;
  let discountTotal = 0;
  let taxableTotal = 0;
  let cgstTotal = 0;
  let sgstTotal = 0;
  let igstTotal = 0;
  let grandTotal = 0;

  for (const row of items) {
    const qty = Number(row.quantity || 0);
    const cost = Number(row.unit_cost || 0);
    const discPct = Number(row.discount_percent || 0);
    const gstRate = row.tax_type === 'taxable' ? Number(row.gst_rate || 0) : 0;

    const gross = qty * cost;
    const disc = gross * (discPct / 100);
    const net = Math.max(0, gross - disc);

    let taxable = net;
    let tax = 0;
    let lineTotal = net;

    if (isTaxInclusive && gstRate > 0) {
      taxable = net / (1 + gstRate / 100);
      tax = net - taxable;
      lineTotal = net;
    } else if (gstRate > 0) {
      tax = taxable * (gstRate / 100);
      lineTotal = taxable + tax;
    }

    subtotal += gross;
    discountTotal += disc;
    taxableTotal += taxable;
    if (supplyType === 'inter_state') {
      igstTotal += tax;
    } else {
      cgstTotal += tax / 2;
      sgstTotal += tax / 2;
    }
    grandTotal += lineTotal;
  }

  return {
    subtotal,
    discountTotal,
    taxableTotal,
    cgstTotal,
    sgstTotal,
    igstTotal,
    grandTotal,
  };
}

export default function PurchasesPage() {
  const [purchases, setPurchases] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [suppliers, setSuppliers] = useState([]);
  const [products, setProducts] = useState([]);

  const [search, setSearch] = useState('');
  const [supplierId, setSupplierId] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState(null);
  const [formSaving, setFormSaving] = useState(false);
  const submitLockRef = useRef(false);
  const purchaseKeyRef = useRef(null);
  const [formError, setFormError] = useState('');
  const [supplierSearch, setSupplierSearch] = useState('');
  const [supplierDropdownOpen, setSupplierDropdownOpen] = useState(false);
  const supplierBoxRef = useRef(null);
  const [form, setForm] = useState({
    supplier_id: '',
    supplier_invoice_number: '',
    purchase_date: getTodayDateStr(),
    due_date: '',
    supply_type: 'intra_state',
    is_tax_inclusive: false,
    notes: '',
    items: [],
  });

  const [detailOpen, setDetailOpen] = useState(false);
  const [detail, setDetail] = useState(null);
  const [detailLoading, setDetailLoading] = useState(false);

  const [actionConfirm, setActionConfirm] = useState(null);
  const [actionLoading, setActionLoading] = useState(false);

  const addToast = useToastStore((s) => s.addToast);

  const loadMeta = useCallback(async () => {
    try {
      const [suppRes, prodRes] = await Promise.all([
        fetchSuppliers({ page: 1, per_page: 100, is_active: '1' }),
        fetchProducts({ page: 1, per_page: 100, is_active: '1' }),
      ]);
      setSuppliers(suppRes.items || []);
      setProducts(prodRes.items || []);
    } catch {
      // Handled by main load
    }
  }, []);

  const loadPurchases = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchPurchases({
        page,
        per_page: 12,
        search: search || undefined,
        supplier_id: supplierId || undefined,
        status: statusFilter,
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
      });
      setPurchases(res.items || []);
      setPagination(res.pagination || { page: 1, total_pages: 1, total: 0 });
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [page, search, supplierId, statusFilter, dateFrom, dateTo]);

  useEffect(() => {
    loadMeta();
  }, [loadMeta]);

  useEffect(() => {
    loadPurchases();
  }, [loadPurchases]);

  useEffect(() => {
    const handleOutside = (e) => {
      if (supplierBoxRef.current && !supplierBoxRef.current.contains(e.target)) {
        setSupplierDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const makeEmptyItem = () => {
    const first = products[0];
    const vars = first?.variants || [];
    const variantQtys = {};
    if (vars.length === 1 && vars[0].size === 'Default') {
      variantQtys[String(vars[0].id)] = '1';
    }
    return {
      product_id: first ? String(first.id) : '',
      unit_cost: first ? String(first.cost_price) : '0.00',
      discount_percent: '0.00',
      gst_rate: first ? String(first.gst_rate) : '0.00',
      tax_type: first ? first.tax_type : 'taxable',
      variant_qtys: variantQtys,
    };
  };

  const openCreateModal = () => {
    setEditingId(null);
    setFormError('');
    setSupplierSearch('');
    setSupplierDropdownOpen(false);
    setForm({
      supplier_id: suppliers[0] ? String(suppliers[0].id) : '',
      supplier_invoice_number: '',
      purchase_date: getTodayDateStr(),
      due_date: '',
      supply_type: 'intra_state',
      is_tax_inclusive: false,
      notes: '',
      items: products.length > 0 ? [makeEmptyItem()] : [],
    });
    setFormOpen(true);
  };

  const openEditDraftModal = async (purchaseId) => {
    setFormError('');
    try {
      const d = await fetchPurchaseDetail(purchaseId);
      setEditingId(d.id);
      const grouped = new Map();
      for (const it of d.items || []) {
        const pid = String(it.product_id);
        if (!grouped.has(pid)) {
          grouped.set(pid, {
            product_id: pid,
            unit_cost: String(it.unit_cost),
            discount_percent: String(it.discount_percent),
            gst_rate: String(it.gst_rate),
            tax_type: 'taxable',
            variant_qtys: {},
          });
        }
        const entry = grouped.get(pid);
        if (it.variant_id) {
          entry.variant_qtys[String(it.variant_id)] = String(Number(it.quantity));
        } else {
          const prod = products.find((p) => String(p.id) === pid);
          const defVar = prod?.variants?.[0];
          if (defVar) {
            entry.variant_qtys[String(defVar.id)] = String(Number(it.quantity));
          }
        }
      }
      setForm({
        supplier_id: String(d.supplier_id),
        supplier_invoice_number: d.supplier_invoice_number || '',
        purchase_date: d.purchase_date,
        due_date: d.due_date || '',
        supply_type: d.supply_type || 'intra_state',
        is_tax_inclusive: Boolean(d.is_tax_inclusive),
        notes: d.notes || '',
        items: Array.from(grouped.values()),
      });
      setFormOpen(true);
    } catch (err) {
      addToast({ title: 'Unable to load draft', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const openDetailModal = async (id) => {
    setDetailOpen(true);
    setDetailLoading(true);
    try {
      const d = await fetchPurchaseDetail(id);
      setDetail(d);
    } catch (err) {
      addToast({ title: 'Failed to load purchase', description: normalizeApiError(err).message, variant: 'error' });
      setDetailOpen(false);
    } finally {
      setDetailLoading(false);
    }
  };

  const handleItemProductChange = (idx, productId) => {
    const prod = products.find((p) => String(p.id) === String(productId));
    const vars = prod?.variants || [];
    const variantQtys = {};
    if (vars.length === 1 && vars[0].size === 'Default') {
      variantQtys[String(vars[0].id)] = '1';
    }
    setForm((prev) => {
      const next = [...prev.items];
      next[idx] = {
        ...next[idx],
        product_id: productId,
        unit_cost: prod ? String(prod.cost_price) : next[idx].unit_cost,
        gst_rate: prod ? String(prod.gst_rate) : next[idx].gst_rate,
        tax_type: prod ? prod.tax_type : 'taxable',
        variant_qtys: variantQtys,
      };
      return { ...prev, items: next };
    });
  };

  const handleItemFieldChange = (idx, field, value) => {
    setForm((prev) => {
      const next = [...prev.items];
      next[idx] = { ...next[idx], [field]: value };
      return { ...prev, items: next };
    });
  };

  const handleVariantQtyChange = (idx, variantId, value) => {
    setForm((prev) => {
      const next = [...prev.items];
      next[idx] = {
        ...next[idx],
        variant_qtys: {
          ...(next[idx].variant_qtys || {}),
          [String(variantId)]: value,
        },
      };
      return { ...prev, items: next };
    });
  };

  const flattenedItems = [];
  for (const item of form.items) {
    const prod = products.find((p) => String(p.id) === String(item.product_id));
    const vars = prod?.variants || [];
    if (vars.length > 0) {
      for (const v of vars) {
        const raw = item.variant_qtys?.[String(v.id)];
        const q = Number(raw || 0);
        if (raw !== undefined && raw !== '' && (!Number.isInteger(q) || q < 0)) {
          setFormError(`Quantity for ${prod?.name} (${v.size} / ${v.colour}) must be a whole number.`);
          return;
        }
        if (Number.isInteger(q) && q > 0) {
          const useVariantCost =
            v.cost_price != null &&
            Number(item.unit_cost) === Number(prod?.cost_price ?? 0);
          const effectiveUnitCost = useVariantCost
            ? Number(v.cost_price)
            : Number(item.unit_cost || 0);
          flattenedItems.push({
            product_id: Number(item.product_id),
            variant_id: Number(v.id),
            quantity: q,
            unit_cost: effectiveUnitCost.toFixed(2),
            discount_percent: Number(item.discount_percent || 0).toFixed(2),
            gst_rate: Number(item.gst_rate || 0).toFixed(2),
            tax_type: item.tax_type || 'taxable',
          });
        }
      }
    }
  }

  const handleSavePurchase = async (targetStatus) => {
    if (!isNotFutureDate(form.purchase_date)) {
      setFormError('Purchase date must be a valid date and cannot be in the future.');
      return;
    }
    if (form.due_date && (!isValidDateStr(form.due_date) || form.due_date < form.purchase_date)) {
      setFormError('Due date cannot be earlier than the purchase date.');
      return;
    }
    if (!form.supplier_id) {
      setFormError('Please select a supplier.');
      return;
    }
    if (flattenedItems.length === 0) {
      setFormError('Enter a positive quantity for at least one product or size/colour variant.');
      return;
    }
    if (submitLockRef.current) return;
    submitLockRef.current = true;

    setFormSaving(true);
    setFormError('');

    const payload = {
      supplier_id: Number(form.supplier_id),
      supplier_invoice_number: form.supplier_invoice_number || null,
      purchase_date: form.purchase_date,
      due_date: form.due_date || null,
      supply_type: form.supply_type,
      is_tax_inclusive: form.is_tax_inclusive,
      status: targetStatus,
      notes: form.notes || null,
      items: flattenedItems.map(({ tax_type, ...rest }) => rest),
    };

    try {
      if (editingId) {
        await updatePurchaseDraft(editingId, payload);
        if (targetStatus === 'received') {
          const { recoveredMessage } = await executeIdempotentRequest({
            keyRef: purchaseKeyRef,
            prefix: 'pur_rcv',
            fn: (key) => receivePurchase(editingId, key),
            alreadyCommittedMessage: 'This purchase was already received.',
          });
          addToast({
            title: recoveredMessage || 'Purchase updated and received into inventory',
            variant: 'success',
          });
        } else {
          addToast({ title: 'Draft purchase updated', variant: 'success' });
        }
      } else {
        const { recoveredMessage } = await executeIdempotentRequest({
          keyRef: purchaseKeyRef,
          prefix: 'pur',
          fn: (key) => createPurchase(payload, key),
          alreadyCommittedMessage: 'This purchase was already recorded.',
        });
        addToast({
          title:
            recoveredMessage ||
            (targetStatus === 'draft'
              ? 'Draft purchase saved'
              : 'Purchase recorded & stock updated'),
          variant: 'success',
        });
      }
      setFormOpen(false);
      loadPurchases();
      if (targetStatus === 'received') {
        window.dispatchEvent(new Event('inventory-updated'));
      }
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    } finally {
      submitLockRef.current = false;
      setFormSaving(false);
    }
  };

  const handleConfirmAction = async () => {
    if (!actionConfirm) return;
    setActionLoading(true);
    try {
      if (actionConfirm.type === 'receive') {
        await receivePurchase(actionConfirm.item.id);
        addToast({ title: 'Purchase received into inventory', variant: 'success' });
      } else if (actionConfirm.type === 'cancel') {
        await cancelPurchase(actionConfirm.item.id);
        addToast({ title: 'Purchase cancelled', variant: 'info' });
      }
      setActionConfirm(null);
      loadPurchases();
    } catch (err) {
      addToast({ title: 'Action failed', description: normalizeApiError(err).message, variant: 'error' });
      setActionConfirm(null);
    } finally {
      setActionLoading(false);
    }
  };

  const preview = computePreviewTotals(flattenedItems, form.supply_type, form.is_tax_inclusive);
  const totalPurchaseQty = flattenedItems.reduce((acc, it) => acc + Number(it.quantity), 0);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Purchases"
        description="Record supplier purchases, calculate GST, and receive goods into inventory."
        actions={
          <Button size="md" onClick={openCreateModal}>
            <Plus className="h-4 w-4" />
            New Purchase
          </Button>
        }
      >
        <div className="grid gap-3 md:grid-cols-5">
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
          placeholder="Search purchase #, supplier..."
        />
        <Select
          aria-label="Filter by supplier"
          value={supplierId}
          onChange={(e) => {
            setSupplierId(e.target.value);
            setPage(1);
          }}
          placeholder="All Suppliers"
          options={suppliers.map((s) => ({ value: String(s.id), label: s.name }))}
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
            { value: 'received', label: 'Received' },
            { value: 'draft', label: 'Draft' },
            { value: 'cancelled', label: 'Cancelled' },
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
          <LoadingSpinner label="Loading purchases..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadPurchases} />
      ) : (
        <div className="space-y-4">
          <Table
            emptyMessage="No purchases recorded yet."
            columns={[
              {
                key: 'purchase_number',
                header: 'Purchase #',
                render: (row) => (
                  <div>
                    <p className="font-medium text-[var(--text-primary)]">{row.purchase_number}</p>
                    {row.supplier_invoice_number && (
                      <p className="text-xs text-[var(--text-muted)]">
                        Ref: {row.supplier_invoice_number}
                      </p>
                    )}
                  </div>
                ),
              },
              { key: 'supplier_name', header: 'Supplier' },
              {
                key: 'purchase_date',
                header: 'Date',
                render: (row) => formatDate(row.purchase_date),
              },
              {
                key: 'total_quantity',
                header: 'Qty',
                align: 'right',
                render: (row) => formatQuantity(row.total_quantity),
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
                render: (row) => <span className="font-medium">{formatCurrency(row.total_amount)}</span>,
              },
              {
                key: 'status',
                header: 'Status',
                render: (row) => (
                  <Badge variant={STATUS_BADGE[row.status] || 'neutral'}>{row.status}</Badge>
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
                    {row.status === 'draft' && (
                      <>
                        <IconButton label="Edit draft" size="sm" onClick={() => openEditDraftModal(row.id)}>
                          <Pencil className="h-3.5 w-3.5" />
                        </IconButton>
                        <IconButton
                          label="Receive into inventory"
                          size="sm"
                          onClick={() => setActionConfirm({ type: 'receive', item: row })}
                        >
                          <CheckCircle2 className="h-3.5 w-3.5 text-emerald-600" />
                        </IconButton>
                      </>
                    )}
                    {row.status !== 'cancelled' && (
                      <IconButton
                        label="Cancel purchase"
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
            data={purchases}
          />

          <Pagination
            page={pagination.page}
            totalPages={pagination.total_pages}
            onPageChange={setPage}
          />
        </div>
      )}

      {/* Create / Edit Draft Purchase Modal */}
      <Modal
        open={formOpen}
        onClose={() => setFormOpen(false)}
        title={editingId ? 'Edit Draft Purchase' : 'New Purchase'}
        size="xl"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setFormOpen(false)}>
              Cancel
            </Button>
            <Button
              variant="secondary"
              size="sm"
              loading={formSaving}
              onClick={() => handleSavePurchase('draft')}
            >
              Save as Draft
            </Button>
            <Button
              size="sm"
              loading={formSaving}
              onClick={() => handleSavePurchase('received')}
            >
              Receive &amp; Update Stock
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          {formError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {formError}
            </p>
          )}

          <div className="grid gap-3 sm:grid-cols-3">
            <div ref={supplierBoxRef} className="relative space-y-1.5">
              <label className="block text-xs font-semibold text-[var(--text-primary)]/90">
                Supplier <span className="text-rose-500">*</span>
              </label>
              {(() => {
                const selectedSup = suppliers.find((s) => String(s.id) === String(form.supplier_id));
                const q = supplierSearch.trim().toLowerCase();
                const filteredSup = q
                  ? suppliers.filter(
                      (s) =>
                        String(s.name || '').toLowerCase().includes(q) ||
                        String(s.phone || '').toLowerCase().includes(q) ||
                        String(s.gstin || '').toLowerCase().includes(q)
                    )
                  : suppliers;
                return (
                  <>
                    <div className="relative flex items-center">
                      <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
                      <input
                        type="text"
                        value={
                          supplierDropdownOpen
                            ? supplierSearch
                            : selectedSup
                            ? `${selectedSup.name}${selectedSup.phone ? ` (${selectedSup.phone})` : ''}`
                            : ''
                        }
                        onFocus={() => {
                          setSupplierSearch('');
                          setSupplierDropdownOpen(true);
                        }}
                        onChange={(e) => {
                          setSupplierSearch(e.target.value);
                          setSupplierDropdownOpen(true);
                        }}
                        placeholder="Search supplier by name or phone..."
                        className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-8 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
                      />
                      {(form.supplier_id || supplierSearch) && (
                        <button
                          type="button"
                          aria-label="Clear supplier"
                          onClick={() => {
                            setForm((f) => ({ ...f, supplier_id: '' }));
                            setSupplierSearch('');
                            setSupplierDropdownOpen(true);
                          }}
                          className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
                        >
                          <X className="h-3.5 w-3.5" />
                        </button>
                      )}
                    </div>
                    {supplierDropdownOpen && (
                      <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
                        {filteredSup.length === 0 ? (
                          <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
                            No matching supplier found.
                          </div>
                        ) : (
                          filteredSup.map((s) => (
                            <button
                              key={s.id}
                              type="button"
                              onClick={() => {
                                setForm((f) => ({ ...f, supplier_id: String(s.id) }));
                                setSupplierSearch(s.name);
                                setSupplierDropdownOpen(false);
                              }}
                              className={`flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-[var(--bg-hover)] ${
                                String(form.supplier_id) === String(s.id)
                                  ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                                  : 'text-[var(--text-primary)]'
                              }`}
                            >
                              <span className="truncate font-medium">{s.name}</span>
                              {s.phone && (
                                <span className="ml-2 shrink-0 text-[11px] text-[var(--text-muted)]">
                                  {s.phone}
                                </span>
                              )}
                            </button>
                          ))
                        )}
                      </div>
                    )}
                  </>
                );
              })()}
              <Link
                to="/suppliers"
                className="mt-1 inline-block text-[11px] text-[var(--accent-text)] hover:underline"
              >
                Manage suppliers →
              </Link>
            </div>
            <Input
              label="Supplier Invoice #"
              value={form.supplier_invoice_number}
              onChange={(e) => setForm((f) => ({ ...f, supplier_invoice_number: e.target.value }))}
            />
            <Input
              label="Purchase Date"
              type="date"
              required
              max={getTodayDateStr()}
              value={form.purchase_date}
              onChange={(e) => setForm((f) => ({ ...f, purchase_date: e.target.value }))}
            />
            <Select
              label="Supply Type"
              value={form.supply_type}
              onChange={(e) => setForm((f) => ({ ...f, supply_type: e.target.value }))}
              options={[
                { value: 'intra_state', label: 'Intra-state (CGST + SGST)' },
                { value: 'inter_state', label: 'Inter-state (IGST)' },
              ]}
            />
            <Input
              label="Due Date"
              type="date"
              min={form.purchase_date || undefined}
              value={form.due_date}
              onChange={(e) => setForm((f) => ({ ...f, due_date: e.target.value }))}
            />
            <div className="flex items-end pb-2">
              <Checkbox
                label="Tax Inclusive Cost"
                checked={form.is_tax_inclusive}
                onChange={(e) => setForm((f) => ({ ...f, is_tax_inclusive: e.target.checked }))}
              />
            </div>
          </div>

          <div className="space-y-2">
            <div className="flex items-center justify-between">
              <span className="text-xs font-semibold text-[var(--text-primary)]">
                Purchase Products &amp; Size/Colour Matrix (Total Qty: {formatQuantity(totalPurchaseQty)})
              </span>
              <Button
                variant="outline"
                size="sm"
                onClick={() => setForm((f) => ({ ...f, items: [...f.items, makeEmptyItem()] }))}
                disabled={products.length === 0}
              >
                <Plus className="h-3.5 w-3.5" />
                Add Product
              </Button>
            </div>

            <div className="max-h-72 space-y-3 overflow-y-auto rounded-lg border border-[var(--border-color)] p-3">
              {form.items.length === 0 ? (
                <p className="py-4 text-center text-xs text-[var(--text-muted)]">
                  No active products available or added.
                </p>
              ) : (
                form.items.map((item, idx) => {
                  const prod = products.find((p) => String(p.id) === String(item.product_id));
                  const vars = prod?.variants || [];
                  const isClothing = vars.some((v) => v.size !== 'Default' || v.colour !== 'Default');
                  const sizes = [...new Set(vars.map((v) => v.size))];
                  const colours = [...new Set(vars.map((v) => v.colour))];
                  const varLookup = new Map(vars.map((v) => [`${v.size}||${v.colour}`, v]));
                  const productQty = vars.reduce((s, v) => s + Number(item.variant_qtys?.[String(v.id)] || 0), 0);

                  return (
                    <div key={idx} className="space-y-2 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/20 p-2.5">
                      <div className="grid items-end gap-2 sm:grid-cols-12">
                        <div className="sm:col-span-5">
                          <div className="flex items-start gap-2.5">
                            <ProductThumbnail
                              productId={prod?.id}
                              imagePath={prod?.image_path}
                              name={prod?.name}
                              size="sm"
                              className="mt-6"
                            />
                            <div className="min-w-0 flex-1">
                              <ProductSearchSelect
                                products={products}
                                value={item.product_id}
                                onChange={(productId) => handleItemProductChange(idx, productId)}
                              />
                            </div>
                          </div>
                        </div>
                        <div className="sm:col-span-2">
                          <Input
                            label="Unit Cost"
                            type="number"
                            step="0.01"
                            value={item.unit_cost}
                            onChange={(e) => handleItemFieldChange(idx, 'unit_cost', e.target.value)}
                          />
                        </div>
                        <div className="sm:col-span-2">
                          <Input
                            label="Disc%"
                            type="number"
                            step="0.01"
                            value={item.discount_percent}
                            onChange={(e) => handleItemFieldChange(idx, 'discount_percent', e.target.value)}
                          />
                        </div>
                        <div className="sm:col-span-2">
                          <Input
                            label="GST%"
                            type="number"
                            step="0.01"
                            value={item.gst_rate}
                            onChange={(e) => handleItemFieldChange(idx, 'gst_rate', e.target.value)}
                          />
                        </div>
                        <div className="flex justify-end sm:col-span-1">
                          <IconButton
                            label="Remove product"
                            size="sm"
                            onClick={() =>
                              setForm((f) => ({
                                ...f,
                                items: f.items.filter((_, i) => i !== idx),
                              }))
                            }
                          >
                            <Trash2 className="h-3.5 w-3.5 text-rose-500" />
                          </IconButton>
                        </div>
                      </div>

                      {isClothing ? (
                        <div className="space-y-1">
                          <div className="flex items-center justify-between text-[11px] text-[var(--text-muted)]">
                            <span>Enter quantities by Size &amp; Colour</span>
                            <span className="font-semibold text-[var(--text-primary)]">
                              Product Qty: {formatQuantity(productQty)} {prod?.unit_short_name}
                            </span>
                          </div>
                          <div className="max-h-44 overflow-auto rounded border border-[var(--border-color)] bg-[var(--bg-surface)]">
                            <table className="w-full border-collapse text-xs">
                              <thead className="sticky top-0 bg-[var(--bg-subtle)]">
                                <tr>
                                  <th className="border-b border-r border-[var(--border-color)] px-2 py-1 text-left font-semibold">
                                    Size \ Colour
                                  </th>
                                  {colours.map((col) => (
                                    <th key={col} className="border-b border-[var(--border-color)] px-2 py-1 text-center font-semibold">
                                      <span className="inline-flex items-center gap-1">
                                        <span
                                          className="h-2 w-2 rounded-full border border-slate-400/50"
                                          style={{ backgroundColor: getColourHex(col) }}
                                        />
                                        {col}
                                      </span>
                                    </th>
                                  ))}
                                </tr>
                              </thead>
                              <tbody>
                                {sizes.map((sz) => (
                                  <tr key={sz} className="border-b border-[var(--border-color)] last:border-b-0">
                                    <td className="border-r border-[var(--border-color)] bg-[var(--bg-subtle)]/40 px-2 py-1 font-semibold">
                                      {sz}
                                    </td>
                                    {colours.map((col) => {
                                      const v = varLookup.get(`${sz}||${col}`);
                                      if (!v) {
                                        return (
                                          <td key={col} className="p-1 text-center text-[11px] text-[var(--text-muted)]">
                                            —
                                          </td>
                                        );
                                      }
                                      return (
                                        <td key={v.id} className="p-1 text-center">
                                          <input
                                            type="number"
                                            min="0"
                                            step="1"
                                            value={item.variant_qtys?.[String(v.id)] ?? ''}
                                            placeholder="0"
                                            onChange={(e) => handleVariantQtyChange(idx, v.id, e.target.value)}
                                            className="w-14 rounded border border-[var(--border-color)] bg-[var(--bg-surface)] px-1.5 py-0.5 text-right text-xs focus:border-blue-500 focus:outline-none"
                                          />
                                          <div className="text-[10px] text-[var(--text-muted)]">
                                            Stk: {Number(v.current_stock)}
                                            {v.cost_price != null && Number(v.cost_price) !== Number(prod?.cost_price ?? 0) && (
                                              <span className="ml-1 font-medium text-[var(--text-secondary)]">
                                                · ₹{Number(v.cost_price).toFixed(0)}
                                              </span>
                                            )}
                                          </div>
                                        </td>
                                      );
                                    })}
                                  </tr>
                                ))}
                              </tbody>
                            </table>
                          </div>
                        </div>
                      ) : (
                        vars[0] && (
                          <div className="w-40">
                            <Input
                              label="Quantity"
                              type="number"
                              min="0"
                              step="1"
                              value={item.variant_qtys?.[String(vars[0].id)] ?? '0'}
                              onChange={(e) => handleVariantQtyChange(idx, vars[0].id, e.target.value)}
                            />
                          </div>
                        )
                      )}
                    </div>
                  );
                })
              )}
            </div>
          </div>

          <div className="grid gap-4 sm:grid-cols-2">
            <Textarea
              label="Notes"
              rows={2}
              value={form.notes}
              onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))}
            />
            <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/50 p-3 text-xs space-y-1">
              <div className="flex justify-between">
                <span className="text-[var(--text-muted)]">Subtotal:</span>
                <span>{formatCurrency(preview.subtotal)}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-[var(--text-muted)]">Discount:</span>
                <span>-{formatCurrency(preview.discountTotal)}</span>
              </div>
              <div className="flex justify-between">
                <span className="text-[var(--text-muted)]">Taxable:</span>
                <span>{formatCurrency(preview.taxableTotal)}</span>
              </div>
              {form.supply_type === 'intra_state' ? (
                <>
                  <div className="flex justify-between">
                    <span className="text-[var(--text-muted)]">CGST + SGST:</span>
                    <span>{formatCurrency(preview.cgstTotal + preview.sgstTotal)}</span>
                  </div>
                </>
              ) : (
                <div className="flex justify-between">
                  <span className="text-[var(--text-muted)]">IGST:</span>
                  <span>{formatCurrency(preview.igstTotal)}</span>
                </div>
              )}
              <div className="flex justify-between border-t border-[var(--border-color)] pt-1.5 font-semibold text-[var(--text-primary)]">
                <span>Estimated Grand Total:</span>
                <span>{formatCurrency(preview.grandTotal)}</span>
              </div>
            </div>
          </div>
        </div>
      </Modal>

      {/* Purchase Detail Modal */}
      <Modal
        open={detailOpen}
        onClose={() => setDetailOpen(false)}
        title={detail ? `Purchase ${detail.purchase_number}` : 'Purchase Details'}
        size="xl"
        footer={
          <Button size="sm" onClick={() => setDetailOpen(false)}>
            Close
          </Button>
        }
      >
        {detailLoading || !detail ? (
          <div className="py-8 text-center">
            <LoadingSpinner label="Loading purchase details..." />
          </div>
        ) : (
          <div className="space-y-4">
            <div className="grid gap-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/50 p-4 text-xs sm:grid-cols-4">
              <div>
                <span className="text-[var(--text-muted)]">Supplier</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">{detail.supplier_name}</p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Purchase Date</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">{formatDate(detail.purchase_date)}</p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Status</span>
                <div className="mt-0.5">
                  <Badge variant={STATUS_BADGE[detail.status] || 'neutral'}>{detail.status}</Badge>
                </div>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Grand Total</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">{formatCurrency(detail.total_amount)}</p>
              </div>
            </div>

            <Table
              columns={[
                { key: 'product_name', header: 'Product' },
                {
                  key: 'variant',
                  header: 'Size / Colour',
                  render: (r) => formatVariantLabel(r.size_snapshot, r.colour_snapshot) || 'Default',
                },
                { key: 'sku', header: 'SKU' },
                { key: 'quantity', header: 'Qty', align: 'right', render: (r) => `${formatQuantity(r.quantity)} ${r.unit_short_name}` },
                { key: 'unit_cost', header: 'Cost', align: 'right', render: (r) => formatCurrency(r.unit_cost) },
                { key: 'taxable_amount', header: 'Taxable', align: 'right', render: (r) => formatCurrency(r.taxable_amount) },
                { key: 'gst_rate', header: 'GST%', align: 'right', render: (r) => `${Number(r.gst_rate)}%` },
                { key: 'line_total', header: 'Total', align: 'right', render: (r) => formatCurrency(r.line_total) },
              ]}
              data={detail.items || []}
            />

            <Card>
              <CardContent className="p-0">
                <div className="border-b border-[var(--border-color)] px-4 py-2 text-xs font-semibold">
                  Related Stock Movements
                </div>
                <Table
                  className="rounded-none border-0"
                  emptyMessage="No stock movements (draft purchase)."
                  columns={[
                    {
                      key: 'created_at',
                      header: 'Date/Time',
                      render: (m) => formatDateTime(m.created_at),
                    },
                    { key: 'product_name', header: 'Product' },
                    { key: 'movement_type', header: 'Type' },
                    { key: 'quantity_change', header: 'Qty Change', align: 'right', render: (m) => formatQuantity(m.quantity_change) },
                    { key: 'balance_after', header: 'Balance', align: 'right', render: (m) => formatQuantity(m.balance_after) },
                  ]}
                  data={detail.stock_movements || []}
                />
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
        title={actionConfirm?.type === 'receive' ? 'Receive Purchase' : 'Cancel Purchase'}
        message={
          actionConfirm?.type === 'receive'
            ? `Receive "${actionConfirm?.item?.purchase_number}" into inventory? This will increase product stock.`
            : `Cancel "${actionConfirm?.item?.purchase_number}"? If already received, stock will be reversed via a traceable movement.`
        }
        confirmLabel={actionConfirm?.type === 'receive' ? 'Receive Stock' : 'Cancel Purchase'}
      />
    </div>
  );
}
