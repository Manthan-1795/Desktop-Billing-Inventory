import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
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
import { formatVariantLabel } from '../utils/clothingVariants';
import { VariantColour, VariantQuantity, VariantSizeSection } from '../components/VariantSizeSection';
import {
  activeVariants, loadPurchaseOptions, purchaseItem, purchasePreview,
  restorePurchaseItems, scanPurchaseVariant, validAmount, purchaseCost, setPurchaseJump,
} from '../utils/purchaseEntry';

const PurchaseProductEditor = lazy(() => import('./ProductsPage'));

const STATUS_BADGE = {
  received: 'success',
  draft: 'warning',
  cancelled: 'danger',
};

function PurchaseVariants({ item, variants, unit, scan, onToggleCosts, onChange, onJump }) {
  const listRef = useRef(null);
  const scannedRow = useRef(null);
  const bySize = new Map();
  let total = 0;
  for (const variant of variants) {
    if (!bySize.has(variant.size)) bySize.set(variant.size, []);
    bySize.get(variant.size).push(variant);
    total += Number(item.variant_qtys[variant.id] || 0);
  }
  const groups = [...bySize].sort(([a], [b]) => Number(a) - Number(b));
  const { jump } = item;
  const hasCustomCosts = variants.some((v) => Number(purchaseCost(item, v.id)) !== Number(item.unit_cost));
  const showCosts = Boolean(jump) || (item.showCosts ?? hasCustomCosts);
  const sizes = groups.map(([size]) => size).filter((size) => Number(size) > 0);

  useEffect(() => {
    // Scroll just the size list. The barcode field stays ready for the next scan.
    const list = listRef.current;
    const row = scannedRow.current;
    if (!scan || !list || !row) return;
    const section = row.closest('table').parentElement;
    const anchor = section.offsetHeight <= list.clientHeight ? section : row;
    const top = anchor.getBoundingClientRect().top - list.getBoundingClientRect().top;
    const offset = anchor === row ? (list.clientHeight - row.offsetHeight) / 2 : 0;
    list.scrollTop += top - offset;
  }, [scan]);

  return (
    <div className="space-y-2.5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <p className="text-xs font-medium text-[var(--text-secondary)]">Purchase quantities</p>
          <p className="text-[11px] text-[var(--text-muted)]">
            {jump ? 'Change a colour’s cost to override the jump for this bill.' : 'Unit cost (all) sets one cost for every variant on this bill.'}
          </p>
        </div>
        <div className="flex flex-wrap items-center gap-3">
          {sizes.length > 1 && (
            <Checkbox
              label="Purchase price jump"
              checked={Boolean(jump)}
              onChange={(e) => onJump(e.target.checked
                ? { base: item.unit_cost, start: sizes[0], step: '10.00' }
                : null)}
            />
          )}
          <Checkbox
            label="Edit cost by size & colour"
            checked={showCosts}
            disabled={Boolean(jump)}
            onChange={(e) => onToggleCosts(e.target.checked)}
          />
          <span className="text-xs font-semibold text-[var(--text-primary)]">
            Total Qty: {formatQuantity(total)} {unit}
          </span>
        </div>
      </div>
      {jump && (
        <div className="grid gap-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-surface)] p-3 sm:grid-cols-[1fr_1fr_2fr] sm:items-end">
          <Select label="Starting size" value={jump.start}
            options={sizes.map((size) => ({ value: size, label: String(size) }))}
            onChange={(e) => onJump({ ...jump, start: e.target.value })} />
          <Input label="Jump amount (₹)" type="number" min="0.01" step="0.01"
            value={jump.step} onChange={(e) => onJump({ ...jump, step: e.target.value })} />
          {jump.error ? <p role="alert" className="text-xs text-rose-600">{jump.error}</p> : (
            <p className="pb-1 text-xs leading-5 text-[var(--text-secondary)]">
              Size {jump.start} starts at {formatCurrency(jump.base)}. Each increase of 2 adds {formatCurrency(jump.step)}.
              {' '}Smaller sizes keep their costs.
            </p>
          )}
        </div>
      )}
      <div ref={listRef} className="max-h-72 space-y-2.5 overflow-y-auto pr-1">
        {groups.map(([size, colours]) => (
          <VariantSizeSection
            key={size}
            size={size}
            count={colours.length}
            quantityHeading="Purchase qty"
            stockHeading="In stock"
            priceHeading={showCosts || hasCustomCosts ? 'Unit cost (₹)' : null}
          >
            {colours.map((v) => {
              const scanned = scan?.variantId === v.id;
              const cost = purchaseCost(item, v.id);
              return (
                <tr
                  key={v.id}
                  ref={scanned ? scannedRow : null}
                  className={scanned ? 'bg-blue-50 dark:bg-blue-950/40' : 'hover:bg-[var(--bg-hover)]/30'}
                >
                  <VariantColour colour={v.colour} />
                  <td className="px-2 text-center">
                    <span className="inline-block min-w-10 rounded-md bg-[var(--bg-subtle)] px-2 py-1 font-semibold tabular-nums text-[var(--text-secondary)]">
                      {formatQuantity(v.current_stock)}
                    </span>
                  </td>
                  {!showCosts && hasCustomCosts && (
                    <td className="px-3 text-right tabular-nums">{formatCurrency(cost)}</td>
                  )}
                  {showCosts && (
                    <td className="px-3 py-1.5 text-right">
                      {jump && item.manualCosts?.[v.id] !== undefined && (
                        <button type="button" className="mr-2 text-xs text-[var(--accent-text)] hover:underline"
                          aria-label={'Reset cost ' + size + ' ' + v.colour}
                          onClick={() => onChange('manualCosts', v.id, undefined)}>Reset</button>
                      )}
                      <input
                        type="number"
                        min="0"
                        step="0.01"
                        aria-label={'Unit cost ' + size + ' ' + v.colour}
                        value={cost}
                        onChange={(e) => onChange('manualCosts', v.id, e.target.value)}
                        className="h-8 w-28 max-w-full rounded border border-[var(--border-color)] bg-[var(--bg-surface)] px-2 text-right text-xs tabular-nums focus:border-blue-500 focus:outline-none"
                      />
                    </td>
                  )}
                  <VariantQuantity
                    size={size}
                    colour={v.colour}
                    value={item.variant_qtys[v.id] ?? ''}
                    onChange={(e) => onChange('variant_qtys', v.id, e.target.value)}
                  />
                </tr>
              );
            })}
          </VariantSizeSection>
        ))}
      </div>
    </div>
  );
}

function blankPurchase() {
  return {
    supplier_id: '',
    supplier_invoice_number: '',
    purchase_date: getTodayDateStr(),
    due_date: '',
    supply_type: 'intra_state',
    is_tax_inclusive: false,
    notes: '',
    items: [],
    paid: '',
    method: 'cash',
    reference: '',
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
  const [form, setForm] = useState(blankPurchase);
  const [creatingProduct, setCreatingProduct] = useState(false);
  const [loadingOptions, setLoadingOptions] = useState(true);
  const [optionsError, setOptionsError] = useState('');
  const [scanMessage, setScanMessage] = useState('');
  const [lastScan, setLastScan] = useState(null);
  const barcodeInput = useRef(null);
  const barcodeMap = useMemo(() => {
    const map = new Map();
    for (const product of products) {
      for (const variant of activeVariants(product)) {
        if (variant.barcode) map.set(String(variant.barcode).trim().toUpperCase(), { product, variant });
      }
    }
    return map;
  }, [products]);

  const [detailOpen, setDetailOpen] = useState(false);
  const [detail, setDetail] = useState(null);
  const [detailLoading, setDetailLoading] = useState(false);

  const [actionConfirm, setActionConfirm] = useState(null);
  const [actionLoading, setActionLoading] = useState(false);

  const addToast = useToastStore((s) => s.addToast);

  const loadMeta = useCallback(async () => {
    setLoadingOptions(true);
    setOptionsError('');
    try {
      const [supplierList, productList] = await Promise.all([
        loadPurchaseOptions(fetchSuppliers), loadPurchaseOptions(fetchProducts),
      ]);
      setSuppliers(supplierList);
      setProducts(productList);
    } catch (err) {
      setOptionsError(normalizeApiError(err).message);
    } finally {
      setLoadingOptions(false);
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

  const startPurchase = (data, id = null) => {
    setEditingId(id);
    setFormError('');
    setSupplierSearch('');
    setSupplierDropdownOpen(false);
    setScanMessage('');
    setLastScan(null);
    purchaseKeyRef.current = null;
    setForm(data);
    setFormOpen(true);
  };

  const openCreateModal = () => startPurchase(blankPurchase());

  const openEditDraftModal = async (purchaseId) => {
    try {
      const d = await fetchPurchaseDetail(purchaseId);
      startPurchase({
        ...blankPurchase(),
        supplier_id: String(d.supplier_id),
        supplier_invoice_number: d.supplier_invoice_number || '',
        purchase_date: d.purchase_date,
        due_date: d.due_date || '',
        supply_type: d.supply_type || 'intra_state',
        is_tax_inclusive: Boolean(Number(d.is_tax_inclusive)),
        notes: d.notes || '',
        items: restorePurchaseItems(d.items, products),
      }, d.id);
    } catch (err) {
      addToast({ title: 'Unable to load draft', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const includeNewProduct = (product) => {
    setCreatingProduct(false);
    if (!product?.id || !activeVariants(product).length) {
      setFormError('Product saved. Select it from the refreshed list to continue.');
      loadMeta();
      return;
    }
    setProducts((current) => [product, ...current.filter((p) => p.id !== product.id)]);
    setForm((f) => ({
      ...f,
      items: [purchaseItem(product), ...f.items.filter((item) => item.product_id)],
    }));
    setFormError('');
    setScanMessage(product.name + ' added to this purchase. Enter quantities below.');
    setLastScan(null);
  };

  const scanBarcode = () => {
    const input = barcodeInput.current;
    if (!input) return;
    const code = input.value.trim().toUpperCase();
    input.value = '';
    input.focus();
    if (!code || formSaving) return;
    const match = barcodeMap.get(code);
    if (!match) {
      setScanMessage('');
      setLastScan(null);
      setFormError('No active variant matches barcode ' + code + '. Check the label or select the product manually.');
      return;
    }
    const { product, variant } = match;
    setForm((f) => ({ ...f, items: scanPurchaseVariant(f.items, product, variant) }));
    setFormError('');
    setLastScan({ variantId: variant.id });
    setScanMessage('Added 1 × ' + product.name + ' · ' + variant.size + ' / ' + variant.colour);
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

  const updateItem = (index, change) => {
    setForm((f) => ({
      ...f,
      items: f.items.map((item, i) => i === index ? change(item) : item),
    }));
  };

  const handleItemProductChange = (idx, productId) => {
    const product = products.find((p) => String(p.id) === String(productId));
    updateItem(idx, (item) => item.product_id === String(productId) ? item : purchaseItem(product));
    setScanMessage('');
    setLastScan(null);
  };

  const handleItemFieldChange = (idx, field, value) => {
    updateItem(idx, (item) => ({
      ...item,
      [field]: value,
      ...(field === 'unit_cost' ? { variant_costs: {}, manualCosts: {} } : {}),
    }));
  };

  const handleVariantChange = (idx, field, id, value) => {
    updateItem(idx, (item) => ({ ...item, [field]: { ...item[field], [id]: value } }));
  };

  const preview = useMemo(() => purchasePreview(form), [form]);
  const totalPurchaseQty = preview.totalQuantity;
  const scannedIndex = lastScan
    ? form.items.findIndex((item) => Number(item.variant_qtys[lastScan.variantId]) > 0)
    : -1;
  const balance = preview.grandTotal - Number(form.paid || 0);

  const handleSavePurchase = async (targetStatus) => {
    if (!isNotFutureDate(form.purchase_date)) {
      setFormError('Purchase date must be a valid date and cannot be in the future.');
      return;
    }
    if (form.due_date && (!isValidDateStr(form.due_date) || form.due_date < form.purchase_date)) {
      setFormError('Due date cannot be earlier than the purchase date.');
      return;
    }
    if (!suppliers.some((s) => String(s.id) === form.supplier_id)) {
      setFormError('Please select a supplier.');
      return;
    }
    if (preview.error || !preview.lines.length) {
      setFormError(preview.error || 'Add a product and enter the quantity.');
      return;
    }
    if (!validAmount(form.paid || 0) || balance < 0) {
      setFormError('Paid now must be between zero and the grand total, with up to two decimal places.');
      return;
    }
    if (Number(form.paid) > 0 && targetStatus === 'draft') {
      setFormError('Clear Paid now to save a draft. A supplier payment can only be recorded when receiving goods.');
      return;
    }
    if (submitLockRef.current) return;
    submitLockRef.current = true;

    setFormSaving(true);
    setFormError('');

    const payload = {
      supplier_id: Number(form.supplier_id),
      supplier_invoice_number: form.supplier_invoice_number.trim() || null,
      purchase_date: form.purchase_date,
      due_date: form.due_date || null,
      supply_type: form.supply_type,
      is_tax_inclusive: form.is_tax_inclusive,
      status: targetStatus,
      notes: form.notes || null,
      items: preview.lines,
    };
    if (Number(form.paid) > 0) {
      payload.payment = {
        amount: Number(form.paid).toFixed(2),
        payment_method: form.method,
        payment_date: getTodayDateStr(),
        reference_number: form.reference.trim() || null,
      };
    }

    try {
      if (editingId) {
        if (targetStatus === 'received') {
          const { recoveredMessage } = await executeIdempotentRequest({
            keyRef: purchaseKeyRef,
            prefix: 'pur_rcv',
            fn: (key) => receivePurchase(editingId, key, payload),
            alreadyCommittedMessage: 'This purchase was already received.',
          });
          addToast({
            title: recoveredMessage || 'Purchase updated and received into inventory',
            variant: 'success',
          });
        } else {
          await updatePurchaseDraft(editingId, payload);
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
        loadMeta();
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
      loadMeta();
      window.dispatchEvent(new Event('inventory-updated'));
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
        title="Purchases"
        description="Record supplier purchases, calculate GST, and receive goods into inventory."
        actions={
          <Button size="md" onClick={openCreateModal} disabled={loadingOptions || Boolean(optionsError)}>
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
      {optionsError && <ErrorState description={optionsError} onRetry={loadMeta} />}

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
                key: 'balance_amount',
                header: 'Balance due',
                align: 'right',
                render: (row) => row.status === 'received' ? formatCurrency(row.balance_amount) : '—',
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
                        <IconButton label="Edit draft" size="sm" disabled={loadingOptions || Boolean(optionsError)} onClick={() => openEditDraftModal(row.id)}>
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
        open={formOpen && !creatingProduct}
        onClose={() => { if (!formSaving) setFormOpen(false); }}
        title={editingId ? 'Edit Draft Purchase' : 'New Purchase'}
        size="xl"
        footer={
          <>
            {formError && <p role="alert" className="mr-auto min-w-0 max-w-sm break-words text-xs text-rose-600 dark:text-rose-400">{formError}</p>}
            <Button variant="outline" size="sm" disabled={formSaving} onClick={() => setFormOpen(false)}>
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
        <fieldset disabled={formSaving} className="min-w-0 space-y-4">
          <p className="text-xs text-[var(--text-muted)]">
            Save a draft to finish later. Receive the goods to add stock and record any payment.
          </p>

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
                                barcodeInput.current?.focus({ preventScroll: true });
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
              maxLength={60}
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
            <div className="flex flex-wrap items-center gap-2">
              <span className="mr-auto text-xs font-semibold text-[var(--text-primary)]">
                Total quantity · {formatQuantity(totalPurchaseQty)}
              </span>
              <div className="flex items-center gap-1">
                <input
                  ref={barcodeInput}
                  autoFocus
                  aria-label="Purchase barcode"
                  placeholder="Scan barcode + Enter"
                  autoComplete="off"
                  className="h-9 w-52 rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-3 text-sm text-[var(--text-primary)] focus:border-[var(--accent)] focus:outline-none"
                  onKeyDown={(event) => {
                    if (event.key === 'Enter') {
                      event.preventDefault();
                      scanBarcode();
                    }
                  }}
                />
                <Button variant="outline" size="sm" onClick={scanBarcode}>Add</Button>
              </div>
              <Button variant="outline" size="sm"
                onClick={() => setForm((f) => ({ ...f, items: [purchaseItem(), ...f.items] }))}
                disabled={!products.length || form.items.some((item) => !item.product_id)}>
                <Plus className="h-3.5 w-3.5" /> Add Existing Product
              </Button>
              <Button variant="outline" size="sm" onClick={() => setCreatingProduct(true)}>
                <Plus className="h-3.5 w-3.5" /> Create New Product
              </Button>
            </div>
            {scanMessage && <p role="status" className="text-xs text-[var(--accent-text)]">{scanMessage}</p>}
            <div className="space-y-3 rounded-lg border border-[var(--border-color)] p-3">
              {form.items.length === 0 ? (
                <p className="py-4 text-center text-xs text-[var(--text-muted)]">
                  Scan a barcode, choose an existing product or create a new one for this purchase.
                </p>
              ) : (
                form.items.map((item, idx) => {
                  const prod = products.find((p) => String(p.id) === String(item.product_id));
                  const vars = activeVariants(prod);
                  const isClothing = vars.some((v) => v.size !== 'Default' || v.colour !== 'Default');

                  return (
                    <div key={item.product_id + '-' + idx} className="space-y-2 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/20 p-2.5">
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
                            label={item.jump ? 'Base cost (₹)' : isClothing ? 'Unit cost (all)' : 'Unit cost (₹)'}
                            min="0"
                            type="number"
                            step="0.01"
                            value={item.jump?.base ?? item.unit_cost}
                            onChange={(e) => {
                              const base = e.target.value;
                              if (item.jump) updateItem(idx, (row) => setPurchaseJump(row, vars, { ...row.jump, base }));
                              else handleItemFieldChange(idx, 'unit_cost', base);
                            }}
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
                            onClick={() => {
                              setScanMessage('');
                              setLastScan(null);
                              setForm((f) => ({ ...f, items: f.items.filter((_, i) => i !== idx) }));
                            }}
                          >
                            <Trash2 className="h-3.5 w-3.5 text-rose-500" />
                          </IconButton>
                        </div>
                      </div>

                      {isClothing ? (
                        <PurchaseVariants
                          item={item}
                          variants={vars}
                          unit={prod.unit_short_name}
                          scan={idx === scannedIndex ? lastScan : null}
                          onToggleCosts={(show) => handleItemFieldChange(idx, 'showCosts', show)}
                          onJump={(rule) => updateItem(idx, (row) => setPurchaseJump(row, vars, rule))}
                          onChange={(field, id, value) => handleVariantChange(idx, field, id, value)}
                        />
                      ) : (
                        vars[0] && (
                          <div className="w-40">
                            <Input
                              label="Quantity"
                              type="number"
                              min="0"
                              step="1"
                              placeholder="0"
                              value={item.variant_qtys[vars[0].id] ?? ''}
                              onChange={(e) => handleVariantChange(idx, 'variant_qtys', vars[0].id, e.target.value)}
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
            <div className="space-y-2">
              <div className="grid grid-cols-2 items-end gap-2">
                <div>
                  <div className="mb-1.5 flex items-center justify-between text-xs font-semibold">
                    <label htmlFor="purchase-paid">Paid now (₹)</label>
                    <button type="button" className="text-[var(--accent-text)]"
                      onClick={() => setForm((f) => ({ ...f, paid: preview.grandTotal.toFixed(2) }))}>Full</button>
                  </div>
                  <Input id="purchase-paid" type="number" placeholder="0.00" min="0" step="0.01"
                    value={form.paid} onChange={(e) => setForm((f) => ({ ...f, paid: e.target.value }))} />
                </div>
                <Select label="Payment method" value={form.method}
                  onChange={(e) => setForm((f) => ({ ...f, method: e.target.value }))}
                  options={[
                    { value: 'cash', label: 'Cash' }, { value: 'upi', label: 'UPI' },
                    { value: 'card', label: 'Card' }, { value: 'bank_transfer', label: 'Bank transfer' },
                    { value: 'cheque', label: 'Cheque' }, { value: 'other', label: 'Other' },
                  ]} />
              </div>
              {Number(form.paid) > 0 && (
                <>
                  <Input label="Payment reference (optional)" maxLength={100} value={form.reference}
                    onChange={(e) => setForm((f) => ({ ...f, reference: e.target.value }))} />
                  <p className="text-xs text-[var(--text-muted)]">
                    Receiving records this payment today. Reverse it in Payments before cancelling a paid purchase.
                  </p>
                </>
              )}
              <Textarea label="Notes" rows={2} value={form.notes}
                onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))} />
            </div>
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
              <div className="flex justify-between">
                <span className="text-[var(--text-muted)]">{form.supply_type === 'intra_state' ? 'CGST + SGST' : 'IGST'}</span>
                <span>{formatCurrency(preview.taxTotal)}</span>
              </div>
              <div className="flex justify-between border-t border-[var(--border-color)] pt-1.5 font-semibold text-[var(--text-primary)]">
                <span>Estimated Grand Total:</span>
                <span>{formatCurrency(preview.grandTotal)}</span>
              </div>
              <div className="flex justify-between pt-1.5 font-semibold">
                <span>Balance due</span>
                <span>{balance < 0 ? 'Payment exceeds total' : formatCurrency(balance)}</span>
              </div>
            </div>
          </div>
        </fieldset>
      </Modal>

      {creatingProduct && (
        <Suspense fallback={<LoadingSpinner label="Opening product form..." />}>
          <PurchaseProductEditor onPurchaseCreated={includeNewProduct} onPurchaseCancel={() => setCreatingProduct(false)} />
        </Suspense>
      )}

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
              {detail.status === 'received' && (
                <>
                  <div>Paid<p className="mt-0.5 font-semibold">{formatCurrency(detail.paid_amount)}</p></div>
                  <div>Balance due<p className="mt-0.5 font-semibold">{formatCurrency(detail.balance_amount)}</p></div>
                </>
              )}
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
