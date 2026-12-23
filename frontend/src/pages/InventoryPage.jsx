import { useCallback, useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { AlertTriangle, ArrowLeftRight, Boxes, PackageCheck, Pencil, Plus, Search, X } from 'lucide-react';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  EmptyState,
  ErrorState,
  Input,
  LoadingSpinner,
  Modal,
  PageHeader,
  Pagination,
  ProductThumbnail,
  RadioGroup,
  SearchInput,
  Select,
  Table,
  Textarea,
  VariantSearchSelect,
} from '../components/ui';
import {
  createStockAdjustment,
  fetchInventorySummary,
  fetchInventoryVariants,
  fetchProducts,
  fetchStockMovements,
  updateVariantMinStock,
} from '../services/inventoryService';
import { CLOTHING_COLOURS, CLOTHING_SIZES, formatVariantLabel, getColourHex } from '../utils/clothingVariants';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDateTime, formatQuantity } from '../utils/formatters';
import { getTodayDateStr } from '../utils/validators';

export default function InventoryPage() {
  const [summary, setSummary] = useState({ metrics: {}, alerts: [] });
  const [variants, setVariants] = useState([]);
  const [varPagination, setVarPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [varSearch, setVarSearch] = useState('');
  const [varSize, setVarSize] = useState('');
  const [varColour, setVarColour] = useState('');
  const [varStatus, setVarStatus] = useState('all');
  const [varPage, setVarPage] = useState(1);

  const [movements, setMovements] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [productsForSelect, setProductsForSelect] = useState([]);

  const [search, setSearch] = useState('');
  const [movementType, setMovementType] = useState('all');
  const [dateFrom, setDateFrom] = useState('');
  const [dateTo, setDateTo] = useState('');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [adjOpen, setAdjOpen] = useState(false);
  const [adjForm, setAdjForm] = useState({
    product_id: '',
    variant_id: '',
    direction: 'increase',
    quantity: '',
    adjustment_date: getTodayDateStr(),
    reason_type: 'audit_correction',
    notes: '',
  });
  const [adjSaving, setAdjSaving] = useState(false);
  const adjLockRef = useRef(false);
  const adjKeyRef = useRef(null);
  const [adjError, setAdjError] = useState('');
  const [prodSearch, setProdSearch] = useState('');
  const [prodDropdownOpen, setProdDropdownOpen] = useState(false);
  const prodBoxRef = useRef(null);
  const location = useLocation();
  const navigate = useNavigate();
  const alertsSectionRef = useRef(null);
  const pendingScrollTokenRef = useRef(null);
  const handledScrollTokenRef = useRef(null);
  const [allAlertsOpen, setAllAlertsOpen] = useState(false);
  const [allAlertsSearch, setAllAlertsSearch] = useState('');
  const [allAlertsStatus, setAllAlertsStatus] = useState('all');

  const addToast = useToastStore((s) => s.addToast);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [sumRes, varRes, movRes, prodRes] = await Promise.all([
        fetchInventorySummary(),
        fetchInventoryVariants({
          page: varPage,
          per_page: 12,
          search: varSearch || undefined,
          size: varSize || undefined,
          colour: varColour || undefined,
          stock_status: varStatus,
        }),
        fetchStockMovements({
          page,
          per_page: 15,
          search: search || undefined,
          movement_type: movementType,
          date_from: dateFrom || undefined,
          date_to: dateTo || undefined,
        }),
        fetchProducts({ page: 1, per_page: 100, is_active: '1' }),
      ]);
      setSummary(sumRes);
      setVariants(varRes.items || []);
      setVarPagination(varRes.pagination || { page: 1, total_pages: 1, total: 0 });
      setMovements(movRes.items || []);
      setPagination(movRes.pagination || { page: 1, total_pages: 1, total: 0 });
      setProductsForSelect(prodRes.items || []);
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [page, search, movementType, dateFrom, dateTo, varPage, varSearch, varSize, varColour, varStatus]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  useEffect(() => {
    const token = location.state?.scrollToAlerts;
    if (!token || handledScrollTokenRef.current === token) return;
    pendingScrollTokenRef.current = token;
    if (location.state?.alertProductId) {
      setAlertSearch('');
      setSelectedAlertProductId(location.state.alertProductId);
    }
    navigate(location.pathname, { replace: true, state: {} });
  }, [location.state, location.pathname, navigate]);

  useEffect(() => {
    if (loading || !pendingScrollTokenRef.current) return;
    if (!alertsSectionRef.current) return;
    handledScrollTokenRef.current = pendingScrollTokenRef.current;
    pendingScrollTokenRef.current = null;
    requestAnimationFrame(() => {
      alertsSectionRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  }, [loading, summary, location.state]);

  useEffect(() => {
    const handleOutside = (e) => {
      if (prodBoxRef.current && !prodBoxRef.current.contains(e.target)) {
        setProdDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const openAdjustmentModal = (preselectedProductId = '', preselectedVariantId = '') => {
    const pid = preselectedProductId
      ? String(preselectedProductId)
      : productsForSelect[0]
        ? String(productsForSelect[0].id)
        : '';
    const prod = productsForSelect.find((p) => String(p.id) === pid);
    const vid = preselectedVariantId
      ? String(preselectedVariantId)
      : prod?.variants?.[0]
        ? String(prod.variants[0].id)
        : '';
    setAdjForm({
      product_id: pid,
      variant_id: vid,
      direction: 'increase',
      quantity: '',
      adjustment_date: getTodayDateStr(),
      reason_type: 'audit_correction',
      notes: '',
    });
    setAdjError('');
    setAdjOpen(true);
  };

  const selectedProduct = productsForSelect.find(
    (p) => String(p.id) === String(adjForm.product_id)
  );
  const selectedVariant = (selectedProduct?.variants || []).find(
    (v) => String(v.id) === String(adjForm.variant_id)
  ) || selectedProduct?.variants?.[0];
  const currentStockNum = Number(selectedVariant?.current_stock ?? selectedProduct?.current_stock ?? 0);
  const adjQtyNum = Number(adjForm.quantity || 0);
  const expectedAfter =
    adjForm.direction === 'increase'
      ? currentStockNum + adjQtyNum
      : currentStockNum - adjQtyNum;

  const handleSaveAdjustment = async (e) => {
    e.preventDefault();
    if (!adjForm.product_id || !adjForm.quantity || !Number.isInteger(adjQtyNum) || adjQtyNum <= 0) {
      setAdjError('Please select a product and enter a whole positive quantity.');
      return;
    }
    if (adjLockRef.current) return;
    adjLockRef.current = true;
    setAdjSaving(true);
    setAdjError('');
    try {
      const { recoveredMessage } = await executeIdempotentRequest({
        keyRef: adjKeyRef,
        prefix: 'adj',
        fn: (key) =>
          createStockAdjustment(
            {
              ...adjForm,
              product_id: Number(adjForm.product_id),
              variant_id: adjForm.variant_id ? Number(adjForm.variant_id) : undefined,
              quantity: adjQtyNum,
            },
            key
          ),
        alreadyCommittedMessage: 'This stock adjustment was already recorded.',
      });
      addToast({ title: recoveredMessage || 'Stock adjustment recorded', variant: 'success' });
      setAdjOpen(false);
      loadData();
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      setAdjError(normalizeApiError(err).message);
    } finally {
      adjLockRef.current = false;
      setAdjSaving(false);
    }
  };

  const [minModalVariant, setMinModalVariant] = useState(null);
  const [minStockInput, setMinStockInput] = useState('');
  const [minSaving, setMinSaving] = useState(false);
  const [minError, setMinError] = useState('');
  const [alertSearch, setAlertSearch] = useState('');
  const [selectedAlertProductId, setSelectedAlertProductId] = useState(null);

  const openMinStockModal = (variantRow) => {
    setMinModalVariant(variantRow);
    setMinStockInput(String(Math.round(Number(variantRow.min_stock_level || 0))));
    setMinError('');
  };

  const handleSaveMinStock = async (e) => {
    e.preventDefault();
    const val = Number(minStockInput);
    if (minStockInput === '' || !Number.isInteger(val) || val < 0) {
      setMinError('Minimum stock must be a non-negative whole number.');
      return;
    }
    setMinSaving(true);
    setMinError('');
    try {
      await updateVariantMinStock(minModalVariant.id, val);
      addToast({ title: 'Minimum stock threshold updated', variant: 'success' });
      setMinModalVariant(null);
      loadData();
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      setMinError(normalizeApiError(err).message);
    } finally {
      setMinSaving(false);
    }
  };

  const metrics = summary.metrics || {};
  const alerts = summary.alerts || [];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Inventory & Stock Ledger"
        description="Monitor stock alerts, record locked stock adjustments, and audit stock movements."
        actions={
          <Button
            size="md"
            onClick={() => openAdjustmentModal()}
            disabled={productsForSelect.length === 0}
          >
            <Plus className="h-4 w-4" />
            New Stock Adjustment
          </Button>
        }
      />

      {loading && !movements.length ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading inventory..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadData} />
      ) : (
        <div className="space-y-6">
          {/* Summary Cards */}
          <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <Card>
              <CardContent>
                <p className="text-xs text-[var(--text-muted)]">Total Products</p>
                <p className="mt-1 text-xl font-semibold tabular-nums">
                  {metrics.total_products ?? 0}
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="text-xs text-[var(--text-muted)]">Low-Stock Variants</p>
                <p className="mt-1 text-xl font-semibold text-amber-600 tabular-nums dark:text-amber-400">
                  {metrics.low_stock_count ?? 0}
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="text-xs text-[var(--text-muted)]">Out-of-Stock Variants</p>
                <p className="mt-1 text-xl font-semibold text-rose-600 tabular-nums dark:text-rose-400">
                  {metrics.out_of_stock_count ?? 0}
                </p>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <p className="text-xs text-[var(--text-muted)]">Stock Value (Cost)</p>
                <p className="mt-1 text-xl font-semibold tabular-nums">
                  {formatCurrency(metrics.total_stock_value ?? 0)}
                </p>
              </CardContent>
            </Card>
          </div>

          {/* Variant-Level Stock Table */}
          <Card>
            <CardHeader>
              <div>
                <CardTitle>Variant-Level Stock (Size &amp; Colour)</CardTitle>
                <CardDescription>
                  Track exact stock per size and colour combination across all clothing products
                </CardDescription>
              </div>
              <Boxes className="h-4 w-4 text-[var(--text-muted)]" />
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="grid gap-3 md:grid-cols-4">
                <SearchInput
                  value={varSearch}
                  onChange={(e) => {
                    setVarSearch(e.target.value);
                    setVarPage(1);
                  }}
                  onClear={() => {
                    setVarSearch('');
                    setVarPage(1);
                  }}
                  placeholder="Search product, SKU, size, colour..."
                />
                <Select
                  aria-label="Filter by size"
                  value={varSize}
                  onChange={(e) => {
                    setVarSize(e.target.value);
                    setVarPage(1);
                  }}
                  placeholder="All Sizes"
                  options={CLOTHING_SIZES.map((s) => ({ value: s, label: `Size ${s}` }))}
                />
                <Select
                  aria-label="Filter by colour"
                  value={varColour}
                  onChange={(e) => {
                    setVarColour(e.target.value);
                    setVarPage(1);
                  }}
                  placeholder="All Colours"
                  options={CLOTHING_COLOURS.map((c) => ({ value: c.name, label: c.name }))}
                />
                <Select
                  aria-label="Filter variant stock status"
                  value={varStatus}
                  onChange={(e) => {
                    setVarStatus(e.target.value);
                    setVarPage(1);
                  }}
                  options={[
                    { value: 'all', label: 'All Stock Status' },
                    { value: 'in_stock', label: 'In Stock' },
                    { value: 'low_stock', label: 'Low Stock' },
                    { value: 'out_of_stock', label: 'Out of Stock' },
                  ]}
                />
              </div>

              <Table
                emptyMessage="No product variants match the current filters."
                columns={[
                  {
                    key: 'product_name',
                    header: 'Product',
                    render: (r) => (
                      <div className="flex items-center gap-2.5">
                        <ProductThumbnail
                          productId={r.product_id}
                          imagePath={r.image_path}
                          name={r.product_name}
                          size="sm"
                        />
                        <div>
                          <p className="font-medium">{r.product_name}</p>
                          <p className="text-xs text-[var(--text-muted)]">{r.variant_sku || r.product_sku}</p>
                        </div>
                      </div>
                    ),
                  },
                  { key: 'size', header: 'Size' },
                  {
                    key: 'colour',
                    header: 'Colour',
                    render: (r) => (
                      <span className="inline-flex items-center gap-1.5">
                        <span
                          className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                          style={{ backgroundColor: r.colour_hex || getColourHex(r.colour) }}
                        />
                        {r.colour}
                      </span>
                    ),
                  },
                  {
                    key: 'current_stock',
                    header: 'Current Stock',
                    align: 'right',
                    render: (r) => (
                      <span className="font-medium">
                        {formatQuantity(r.current_stock)} {r.unit_short_name}
                      </span>
                    ),
                  },
                  {
                    key: 'min_stock_level',
                    header: 'Min Stock',
                    align: 'right',
                    render: (r) => (
                      <button
                        type="button"
                        onClick={() => openMinStockModal(r)}
                        title="Edit minimum stock threshold"
                        className="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-xs text-[var(--text-secondary)] hover:bg-[var(--bg-hover)] hover:text-[var(--text-primary)]"
                      >
                        <span className="tabular-nums">{formatQuantity(r.min_stock_level)}</span>
                        <Pencil className="h-3 w-3 opacity-60" />
                      </button>
                    ),
                  },
                  {
                    key: 'cost_price',
                    header: 'Cost',
                    align: 'right',
                    render: (r) => (
                      <span className="text-xs text-[var(--text-secondary)]">
                        {formatCurrency(r.cost_price)}
                      </span>
                    ),
                  },
                  {
                    key: 'selling_price',
                    header: 'Selling',
                    align: 'right',
                    render: (r) => (
                      <span className="text-xs font-medium text-[var(--text-primary)]">
                        {formatCurrency(r.selling_price)}
                      </span>
                    ),
                  },
                  {
                    key: 'status',
                    header: 'Status',
                    render: (r) => {
                      const cur = Number(r.current_stock);
                      const min = Number(r.min_stock_level);
                      if (cur <= 0) return <Badge variant="danger">Out of Stock</Badge>;
                      if (min > 0 && cur <= min) return <Badge variant="warning">Low Stock</Badge>;
                      return <Badge variant="success">In Stock</Badge>;
                    },
                  },
                  {
                    key: 'actions',
                    header: 'Action',
                    align: 'right',
                    render: (r) => (
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => openAdjustmentModal(r.product_id, r.id)}
                      >
                        Adjust
                      </Button>
                    ),
                  },
                ]}
                data={variants}
              />

              <Pagination
                page={varPagination.page}
                totalPages={varPagination.total_pages}
                onPageChange={setVarPage}
              />
            </CardContent>
          </Card>

          {/* Movement History */}
          <Card>
            <CardHeader>
              <div>
                <CardTitle>Stock Movement Ledger</CardTitle>
                <CardDescription>
                  Immutable audit trail of all opening stock and adjustment movements
                </CardDescription>
              </div>
              <ArrowLeftRight className="h-4 w-4 text-[var(--text-muted)]" />
            </CardHeader>
            <CardContent className="space-y-4">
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
                  placeholder="Search product, SKU, ref..."
                />
                <Select
                  aria-label="Filter by movement type"
                  value={movementType}
                  onChange={(e) => {
                    setMovementType(e.target.value);
                    setPage(1);
                  }}
                  options={[
                    { value: 'all', label: 'All Movement Types' },
                    { value: 'opening', label: 'Opening Stock' },
                    { value: 'adjustment_in', label: 'Adjustment (+)' },
                    { value: 'adjustment_out', label: 'Adjustment (-)' },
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

              <Table
                emptyMessage="No stock movements found."
                columns={[
                  {
                    key: 'created_at',
                    header: 'Date & Time',
                    render: (r) => formatDateTime(r.created_at),
                  },
                  {
                    key: 'product_name',
                    header: 'Product',
                    render: (r) => (
                      <div>
                        <p className="font-medium">{r.product_name}</p>
                        <p className="text-xs text-[var(--text-muted)]">{r.product_sku}</p>
                      </div>
                    ),
                  },
                  {
                    key: 'variant',
                    header: 'Size / Colour',
                    render: (r) => formatVariantLabel(r.variant_size, r.variant_colour) || 'Default',
                  },
                  {
                    key: 'movement_type',
                    header: 'Type',
                    render: (r) => (
                      <Badge
                        variant={
                          r.movement_type === 'adjustment_out'
                            ? 'warning'
                            : r.movement_type === 'opening'
                              ? 'info'
                              : 'success'
                        }
                      >
                        {r.movement_type}
                      </Badge>
                    ),
                  },
                  {
                    key: 'quantity_change',
                    header: 'Change',
                    align: 'right',
                    render: (r) => (
                      <span
                        className={
                          Number(r.quantity_change) < 0
                            ? 'font-medium text-rose-600 dark:text-rose-400'
                            : 'font-medium text-emerald-600 dark:text-emerald-400'
                        }
                      >
                        {Number(r.quantity_change) > 0 ? '+' : ''}
                        {formatQuantity(r.quantity_change)} {r.unit_short_name}
                      </span>
                    ),
                  },
                  {
                    key: 'balance_after',
                    header: 'Balance After',
                    align: 'right',
                    render: (r) => `${formatQuantity(r.balance_after)} ${r.unit_short_name}`,
                  },
                  {
                    key: 'reference',
                    header: 'Reference',
                    render: (r) =>
                      r.adjustment_number || `${r.reference_type} #${r.reference_id ?? ''}`,
                  },
                  { key: 'notes', header: 'Notes', render: (r) => r.notes || '—' },
                ]}
                data={movements}
              />

              <Pagination
                page={pagination.page}
                totalPages={pagination.total_pages}
                onPageChange={setPage}
              />
            </CardContent>
          </Card>

          {/* Low & Out-of-Stock Variant Alerts (Single Card + Search) */}
          <Card
            id="variant-stock-alerts"
            ref={alertsSectionRef}
            className="scroll-mt-20"
          >
            <CardHeader className="flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
              <div>
                <CardTitle>Variant Stock Alerts</CardTitle>
                <CardDescription>
                  Search by product name or colour to inspect low and out-of-stock variants
                </CardDescription>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <SearchInput
                  value={alertSearch}
                  onChange={(e) => {
                    setAlertSearch(e.target.value);
                    setSelectedAlertProductId(null);
                  }}
                  onClear={() => {
                    setAlertSearch('');
                    setSelectedAlertProductId(null);
                  }}
                  placeholder="Search product or colour (e.g. Straight, Black)..."
                  className="w-full sm:w-72"
                />
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => {
                    setAllAlertsSearch(alertSearch);
                    setAllAlertsStatus('all');
                    setAllAlertsOpen(true);
                  }}
                >
                  Show All Alerts ({Number(metrics.low_stock_count ?? 0) + Number(metrics.out_of_stock_count ?? 0)})
                </Button>
              </div>
            </CardHeader>
            <CardContent>
              {(() => {
                const q = alertSearch.trim().toLowerCase();
                const alertMap = new Map(
                  alerts.map((g) => [String(g.product_id || g.id), g])
                );

                // Empty inventory / no alerts when search is empty
                if (!q && alerts.length === 0) {
                  return (
                    <EmptyState
                      icon={PackageCheck}
                      title="No stock alerts"
                      description="All active product variants are above their minimum stock levels."
                      className="py-8"
                    />
                  );
                }

                let matchingProducts = [];
                if (!q) {
                  matchingProducts = alerts.map((g) => ({
                    id: g.product_id || g.id,
                    name: g.name,
                    sku: g.sku,
                    image_path: g.image_path,
                    unit_short_name: g.unit_short_name,
                  }));
                } else {
                  matchingProducts = productsForSelect.filter((p) => {
                    if (
                      String(p.name || '').toLowerCase().includes(q) ||
                      String(p.sku || '').toLowerCase().includes(q)
                    ) {
                      return true;
                    }
                    return (p.variants || []).some((v) =>
                      String(v.colour || '').toLowerCase().includes(q)
                    );
                  });
                }

                if (q && matchingProducts.length === 0) {
                  return (
                    <EmptyState
                      icon={Search}
                      title="No matching products found"
                      description={`No active products or variant colours match "${alertSearch.trim()}".`}
                      className="py-8"
                    />
                  );
                }

                const activeProd =
                  matchingProducts.find(
                    (p) => String(p.id) === String(selectedAlertProductId)
                  ) || matchingProducts[0];

                const activeGroup = activeProd
                  ? alertMap.get(String(activeProd.id))
                  : null;
                const activeAlertVars = activeGroup?.variants || [];

                return (
                  <div className="space-y-3">
                    {q && matchingProducts.length > 1 && (
                      <div className="flex flex-wrap items-center gap-1.5">
                        <span className="text-[11px] font-medium text-[var(--text-muted)]">
                          Matching ({matchingProducts.length}):
                        </span>
                        {matchingProducts.slice(0, 8).map((mp) => {
                          const isSelected = String(mp.id) === String(activeProd?.id);
                          return (
                            <button
                              key={mp.id}
                              type="button"
                              onClick={() => setSelectedAlertProductId(mp.id)}
                              className={`rounded-md border px-2.5 py-1 text-xs font-medium transition-colors cursor-pointer ${
                                isSelected
                                  ? 'border-[var(--accent)] bg-[var(--accent-soft)] text-[var(--accent-text)]'
                                  : 'border-[var(--border-color)] bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:bg-[var(--bg-hover)]'
                              }`}
                            >
                              {mp.name}
                            </button>
                          );
                        })}
                        {matchingProducts.length > 8 && (
                          <span className="text-[11px] text-[var(--text-muted)]">
                            +{matchingProducts.length - 8} more
                          </span>
                        )}
                      </div>
                    )}

                    {activeProd && (
                      <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/25 p-3">
                        <div className="flex flex-wrap items-center justify-between gap-2 pb-2.5">
                          <div className="flex items-center gap-2.5">
                            <ProductThumbnail
                              productId={activeProd.id}
                              imagePath={activeProd.image_path}
                              name={activeProd.name}
                              size="xs"
                            />
                            <div>
                              <p className="text-sm font-semibold text-[var(--text-primary)]">
                                {activeProd.name}
                                <span className="ml-2 text-xs font-normal text-[var(--text-muted)]">
                                  ({activeProd.sku})
                                </span>
                              </p>
                            </div>
                          </div>
                          {activeAlertVars.length === 0 ? (
                            <Badge variant="success">All variants healthy</Badge>
                          ) : (
                            <Badge variant={activeGroup?.stock_status === 'out_of_stock' ? 'danger' : 'warning'}>
                              {activeAlertVars.length}{' '}
                              {activeAlertVars.length === 1 ? 'variant requires' : 'variants require'} attention
                            </Badge>
                          )}
                        </div>

                        {activeAlertVars.length === 0 ? (
                          <div className="rounded-md border border-[var(--border-color)] bg-[var(--bg-surface)] px-4 py-6 text-center text-xs text-[var(--text-muted)]">
                            All variants are healthy for <strong>{activeProd.name}</strong>.
                          </div>
                        ) : (
                          <div className="max-h-64 divide-y divide-[var(--border-color)] overflow-y-auto rounded-md border border-[var(--border-color)] bg-[var(--bg-surface)]">
                            {activeAlertVars.map((v) => (
                              <div
                                key={v.variant_id || v.id}
                                className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs"
                              >
                                <div className="flex items-center gap-2">
                                  <span
                                    className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                                    style={{ backgroundColor: v.colour_hex || getColourHex(v.colour) }}
                                  />
                                  <span className="font-semibold text-[var(--text-primary)]">
                                    {v.size === 'Default' ? 'Default' : `Size ${v.size}`}
                                  </span>
                                  <span className="text-[var(--text-secondary)]">· {v.colour}</span>
                                </div>
                                <div className="flex items-center gap-3">
                                  <span className="tabular-nums text-[var(--text-secondary)]">
                                    Current: <strong>{formatQuantity(v.current_stock)}</strong> · Min:{' '}
                                    <strong>{formatQuantity(v.min_stock_level)}</strong> {activeProd.unit_short_name}
                                  </span>
                                  <Badge variant={v.stock_status === 'out_of_stock' ? 'danger' : 'warning'}>
                                    <AlertTriangle className="h-3 w-3" />
                                    {v.stock_status === 'out_of_stock' ? 'Out of Stock' : 'Low Stock'}
                                  </Badge>
                                  <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => openAdjustmentModal(activeProd.id, v.variant_id || v.id)}
                                  >
                                    Adjust
                                  </Button>
                                </div>
                              </div>
                            ))}
                          </div>
                        )}
                      </div>
                    )}
                  </div>
                );
              })()}
            </CardContent>
          </Card>
        </div>
      )}

      {/* Stock Adjustment Modal */}
      <Modal
        open={adjOpen}
        onClose={() => setAdjOpen(false)}
        title="Record Stock Adjustment"
        description="Updates product stock atomically with row-level locking and appends to the movement ledger."
        size="md"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setAdjOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="adjustment-form" size="sm" loading={adjSaving}>
              Save Adjustment
            </Button>
          </>
        }
      >
        <form id="adjustment-form" onSubmit={handleSaveAdjustment} className="space-y-4">
          {adjError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {adjError}
            </p>
          )}

          <div ref={prodBoxRef} className="relative space-y-1.5">
            <label className="block text-xs font-semibold text-[var(--text-primary)]/90">
              Product <span className="text-rose-500">*</span>
            </label>
            {(() => {
              const q = prodSearch.trim().toLowerCase();
              const filteredProds = q
                ? productsForSelect.filter(
                    (p) =>
                      String(p.name || '').toLowerCase().includes(q) ||
                      String(p.sku || '').toLowerCase().includes(q)
                  )
                : productsForSelect;
              return (
                <>
                  <div className="relative flex items-center">
                    <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
                    <input
                      type="text"
                      value={
                        prodDropdownOpen
                          ? prodSearch
                          : selectedProduct
                          ? `${selectedProduct.name} (${selectedProduct.sku})`
                          : ''
                      }
                      onFocus={() => {
                        setProdSearch('');
                        setProdDropdownOpen(true);
                      }}
                      onChange={(e) => {
                        setProdSearch(e.target.value);
                        setProdDropdownOpen(true);
                      }}
                      placeholder="Search product by name or SKU..."
                      className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-8 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
                    />
                    {(adjForm.product_id || prodSearch) && (
                      <button
                        type="button"
                        aria-label="Clear product"
                        onClick={() => {
                          setAdjForm((f) => ({ ...f, product_id: '', variant_id: '' }));
                          setProdSearch('');
                          setProdDropdownOpen(true);
                        }}
                        className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
                      >
                        <X className="h-3.5 w-3.5" />
                      </button>
                    )}
                  </div>
                  {prodDropdownOpen && (
                    <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
                      {filteredProds.length === 0 ? (
                        <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
                          No matching product found.
                        </div>
                      ) : (
                        filteredProds.map((p) => (
                          <button
                            key={p.id}
                            type="button"
                            onClick={() => {
                              const pid = String(p.id);
                              const firstVar = p.variants?.[0];
                              setAdjForm((f) => ({
                                ...f,
                                product_id: pid,
                                variant_id: firstVar ? String(firstVar.id) : '',
                              }));
                              setProdSearch(p.name);
                              setProdDropdownOpen(false);
                            }}
                            className={`flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-[var(--bg-hover)] ${
                              String(adjForm.product_id) === String(p.id)
                                ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                                : 'text-[var(--text-primary)]'
                            }`}
                          >
                            <span className="truncate font-medium">
                              {p.name} <span className="text-[var(--text-muted)]">({p.sku})</span>
                            </span>
                            <span className="ml-2 shrink-0 text-[11px] text-[var(--text-muted)]">
                              Total: {formatQuantity(p.current_stock)} {p.unit_short_name}
                            </span>
                          </button>
                        ))
                      )}
                    </div>
                  )}
                </>
              );
            })()}
          </div>

          {selectedProduct && (selectedProduct.variants || []).length > 0 && (
            <VariantSearchSelect
              variants={selectedProduct.variants || []}
              value={adjForm.variant_id || (selectedVariant ? String(selectedVariant.id) : '')}
              onChange={(variantId) => setAdjForm((f) => ({ ...f, variant_id: variantId }))}
              showPrice={false}
            />
          )}

          <RadioGroup
            name="direction"
            label="Adjustment Direction"
            value={adjForm.direction}
            onChange={(val) => setAdjForm((f) => ({ ...f, direction: val }))}
            options={[
              { value: 'increase', label: 'Increase (+)' },
              { value: 'decrease', label: 'Decrease (-)' },
            ]}
          />

          <div className="grid gap-4 sm:grid-cols-2">
            <Input
              label="Quantity"
              type="number"
              min="1"
              step="1"
              required
              value={adjForm.quantity}
              onChange={(e) => setAdjForm((f) => ({ ...f, quantity: e.target.value }))}
              placeholder="0"
            />
            <Input
              label="Adjustment Date"
              type="date"
              required
              max={getTodayDateStr()}
              value={adjForm.adjustment_date}
              onChange={(e) =>
                setAdjForm((f) => ({ ...f, adjustment_date: e.target.value }))
              }
            />
          </div>

          <Select
            label="Reason"
            required
            value={adjForm.reason_type}
            onChange={(e) => setAdjForm((f) => ({ ...f, reason_type: e.target.value }))}
            options={[
              { value: 'audit_correction', label: 'Audit Correction' },
              { value: 'damage', label: 'Damage' },
              { value: 'loss', label: 'Loss / Theft' },
              { value: 'expired', label: 'Expired' },
              { value: 'opening_stock', label: 'Opening Stock Correction' },
              { value: 'other', label: 'Other' },
            ]}
          />

          <Textarea
            label="Notes"
            rows={2}
            value={adjForm.notes}
            onChange={(e) => setAdjForm((f) => ({ ...f, notes: e.target.value }))}
            placeholder="Reason or reference notes"
          />

          {selectedProduct && (
            <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/60 p-3 text-xs">
              <div className="flex justify-between">
                <span className="text-[var(--text-muted)]">Current Stock:</span>
                <span className="font-medium">{formatQuantity(currentStockNum)} {selectedProduct.unit_short_name}</span>
              </div>
              <div className="mt-1 flex justify-between">
                <span className="text-[var(--text-muted)]">Adjustment:</span>
                <span className="font-medium">
                  {adjForm.direction === 'increase' ? '+' : '-'}
                  {formatQuantity(adjQtyNum)} {selectedProduct.unit_short_name}
                </span>
              </div>
              <div className="mt-1.5 flex justify-between border-t border-[var(--border-color)] pt-1.5">
                <span className="font-semibold text-[var(--text-primary)]">Expected New Stock:</span>
                <span
                  className={`font-semibold ${
                    expectedAfter < 0
                      ? 'text-rose-600 dark:text-rose-400'
                      : 'text-[var(--text-primary)]'
                  }`}
                >
                  {formatQuantity(expectedAfter)} {selectedProduct.unit_short_name}
                </span>
              </div>
            </div>
          )}
        </form>
      </Modal>

      {/* Edit Variant Minimum Stock Modal */}
      <Modal
        open={Boolean(minModalVariant)}
        onClose={() => setMinModalVariant(null)}
        title="Edit Variant Minimum Stock"
        size="sm"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setMinModalVariant(null)}>
              Cancel
            </Button>
            <Button type="submit" form="min-stock-form" size="sm" loading={minSaving}>
              Save Threshold
            </Button>
          </>
        }
      >
        <form id="min-stock-form" onSubmit={handleSaveMinStock} className="space-y-4">
          {minError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {minError}
            </p>
          )}
          {minModalVariant && (
            <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/50 px-3 py-2 text-xs">
              <p className="font-semibold text-[var(--text-primary)]">{minModalVariant.product_name}</p>
              <p className="mt-0.5 text-[var(--text-muted)]">
                {minModalVariant.size === 'Default' ? 'Default' : `Size ${minModalVariant.size}`} · {minModalVariant.colour} · Current Stock:{' '}
                <strong>{formatQuantity(minModalVariant.current_stock)}</strong> {minModalVariant.unit_short_name}
              </p>
            </div>
          )}
          <Input
            label="Minimum Stock Threshold"
            type="number"
            min="0"
            step="1"
            required
            value={minStockInput}
            onChange={(e) => setMinStockInput(e.target.value)}
            hint="Alert triggers when current stock is at or below this number (0 disables low-stock alert for this variant)."
          />
        </form>
      </Modal>

      {/* All Variant Stock Alerts Modal */}
      <Modal
        open={allAlertsOpen}
        onClose={() => setAllAlertsOpen(false)}
        title="All Variant Stock Alerts"
        description="Complete list of all affected product, colour, and size combinations requiring replenishment."
        size="xl"
        footer={
          <Button size="sm" onClick={() => setAllAlertsOpen(false)}>
            Close
          </Button>
        }
      >
        {(() => {
          if (loading) {
            return (
              <div className="py-8 text-center">
                <LoadingSpinner label="Loading variant stock alerts..." />
              </div>
            );
          }

          const totalActiveAlerts =
            Number(metrics.low_stock_count ?? 0) + Number(metrics.out_of_stock_count ?? 0);

          if (alerts.length === 0 || totalActiveAlerts === 0) {
            return (
              <EmptyState
                icon={PackageCheck}
                title="All stock levels healthy"
                description="All active product variants are above their minimum stock levels."
                className="py-10"
              />
            );
          }

          const q = allAlertsSearch.trim().toLowerCase();
          const compareSizes = (a, b) => {
            const na = Number(a.size);
            const nb = Number(b.size);
            if (Number.isFinite(na) && Number.isFinite(nb)) return na - nb;
            return String(a.size || '').localeCompare(String(b.size || ''), undefined, {
              numeric: true,
              sensitivity: 'base',
            });
          };

          const filteredGroups = alerts
            .map((group) => {
              const prodMatches =
                !q ||
                String(group.name || '').toLowerCase().includes(q) ||
                String(group.sku || '').toLowerCase().includes(q);
              const matchingVars = (group.variants || []).filter((v) => {
                const statusOk =
                  allAlertsStatus === 'all' || v.stock_status === allAlertsStatus;
                if (!statusOk) return false;
                if (!q || prodMatches) return true;
                return String(v.colour || '').toLowerCase().includes(q);
              });
              return { ...group, variants: matchingVars };
            })
            .filter((g) => g.variants.length > 0)
            .sort((a, b) => String(a.name || '').localeCompare(String(b.name || ''), undefined, { sensitivity: 'base' }));

          const filteredLowCount = filteredGroups.reduce(
            (sum, g) => sum + g.variants.filter((v) => v.stock_status === 'low_stock').length,
            0
          );
          const filteredOutCount = filteredGroups.reduce(
            (sum, g) => sum + g.variants.filter((v) => v.stock_status === 'out_of_stock').length,
            0
          );
          const filteredTotal = filteredLowCount + filteredOutCount;

          return (
            <div className="space-y-4">
              <div className="flex flex-col gap-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/40 p-3 sm:flex-row sm:items-center sm:justify-between">
                <SearchInput
                  value={allAlertsSearch}
                  onChange={(e) => setAllAlertsSearch(e.target.value)}
                  onClear={() => setAllAlertsSearch('')}
                  placeholder="Search by product name or colour..."
                  className="w-full sm:w-72"
                />
                <div className="flex flex-wrap items-center gap-1.5">
                  {[
                    { key: 'all', label: 'All Alerts' },
                    { key: 'low_stock', label: 'Low Stock' },
                    { key: 'out_of_stock', label: 'Out of Stock' },
                  ].map((opt) => (
                    <button
                      key={opt.key}
                      type="button"
                      onClick={() => setAllAlertsStatus(opt.key)}
                      className={`rounded-md border px-2.5 py-1 text-xs font-medium transition-colors cursor-pointer ${
                        allAlertsStatus === opt.key
                          ? 'border-[var(--accent)] bg-[var(--accent-soft)] text-[var(--accent-text)]'
                          : 'border-[var(--border-color)] bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:bg-[var(--bg-hover)]'
                      }`}
                    >
                      {opt.label}
                    </button>
                  ))}
                </div>
              </div>

              <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--text-secondary)]">
                <span>
                  Showing <strong>{filteredTotal}</strong> affected{' '}
                  {filteredTotal === 1 ? 'variant' : 'variants'} across{' '}
                  <strong>{filteredGroups.length}</strong>{' '}
                  {filteredGroups.length === 1 ? 'product' : 'products'}
                </span>
                <span className="tabular-nums">
                  {filteredLowCount} Low Stock · {filteredOutCount} Out of Stock
                </span>
              </div>

              {filteredGroups.length === 0 ? (
                <EmptyState
                  icon={Search}
                  title="No matching alerts found"
                  description="Try clearing your search or switching the alert status filter."
                  className="py-8"
                />
              ) : (
                <div className="max-h-[60vh] space-y-3 overflow-y-auto pr-1">
                  {filteredGroups.map((group) => {
                    const colourMap = new Map();
                    for (const v of group.variants) {
                      const col = v.colour || 'Default';
                      if (!colourMap.has(col)) colourMap.set(col, []);
                      colourMap.get(col).push(v);
                    }
                    const sortedColours = Array.from(colourMap.keys()).sort((a, b) =>
                      String(a).localeCompare(String(b), undefined, { sensitivity: 'base' })
                    );

                    return (
                      <div
                        key={group.product_id || group.id}
                        className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-surface)] p-3"
                      >
                        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-color)] pb-2.5">
                          <div className="flex items-center gap-2.5">
                            <ProductThumbnail
                              productId={group.product_id || group.id}
                              imagePath={group.image_path}
                              name={group.name}
                              size="xs"
                            />
                            <div>
                              <p className="text-sm font-semibold text-[var(--text-primary)]">
                                {group.name}
                                <span className="ml-2 text-xs font-normal text-[var(--text-muted)]">
                                  ({group.sku})
                                </span>
                              </p>
                            </div>
                          </div>
                          <div className="flex items-center gap-2">
                            <Badge variant={group.stock_status === 'out_of_stock' ? 'danger' : 'warning'}>
                              {group.variants.length}{' '}
                              {group.variants.length === 1 ? 'alert' : 'alerts'}
                            </Badge>
                            <Button
                              type="button"
                              variant="ghost"
                              size="sm"
                              onClick={() => {
                                setAllAlertsOpen(false);
                                navigate('/products', {
                                  state: { viewProductId: group.product_id || group.id },
                                });
                              }}
                            >
                              View Product
                            </Button>
                          </div>
                        </div>

                        <div className="mt-2.5 space-y-2">
                          {sortedColours.map((colourName) => {
                            const colVars = [...colourMap.get(colourName)].sort(compareSizes);
                            const colHex = colVars[0]?.colour_hex || getColourHex(colourName);
                            return (
                              <div
                                key={colourName}
                                className="rounded-md border border-[var(--border-color)] bg-[var(--bg-subtle)]/25"
                              >
                                <div className="flex items-center justify-between border-b border-[var(--border-color)] px-3 py-1.5 text-xs">
                                  <span className="inline-flex items-center gap-1.5 font-semibold text-[var(--text-primary)]">
                                    <span
                                      className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                                      style={{ backgroundColor: colHex }}
                                    />
                                    {colourName}
                                  </span>
                                  <span className="text-[11px] text-[var(--text-muted)]">
                                    {colVars.length} {colVars.length === 1 ? 'size' : 'sizes'}
                                  </span>
                                </div>
                                <div className="divide-y divide-[var(--border-color)]/70">
                                  {colVars.map((v) => (
                                    <div
                                      key={v.variant_id || v.id}
                                      className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs"
                                    >
                                      <span className="font-medium text-[var(--text-primary)]">
                                        {v.size === 'Default' ? 'Default' : `Size ${v.size}`}
                                      </span>
                                      <div className="flex flex-wrap items-center gap-3">
                                        <span className="tabular-nums text-[var(--text-secondary)]">
                                          Current: <strong>{formatQuantity(v.current_stock)}</strong> · Min:{' '}
                                          <strong>{formatQuantity(v.min_stock_level)}</strong> {group.unit_short_name}
                                        </span>
                                        <Badge variant={v.stock_status === 'out_of_stock' ? 'danger' : 'warning'}>
                                          <AlertTriangle className="h-3 w-3" />
                                          {v.stock_status === 'out_of_stock' ? 'Out of Stock' : 'Low Stock'}
                                        </Badge>
                                        <Button
                                          variant="outline"
                                          size="sm"
                                          onClick={() => {
                                            setAllAlertsOpen(false);
                                            openAdjustmentModal(group.product_id || group.id, v.variant_id || v.id);
                                          }}
                                        >
                                          Adjust
                                        </Button>
                                      </div>
                                    </div>
                                  ))}
                                </div>
                              </div>
                            );
                          })}
                        </div>
                      </div>
                    );
                  })}
                </div>
              )}
            </div>
          );
        })()}
      </Modal>
    </div>
  );
}
