import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { Plus, Receipt, Search, Trash2, UserPlus, X } from 'lucide-react';
import {
  Button,
  Card,
  CardContent,
  CardHeader,
  CardTitle,
  Checkbox,
  ErrorState,
  IconButton,
  Input,
  LoadingSpinner,
  PageHeader,
  ProductSearchSelect,
  ProductThumbnail,
  Select,
  Textarea,
  VariantSearchSelect,
} from '../components/ui';
import { fetchCustomers } from '../services/partyService';
import { fetchProducts } from '../services/inventoryService';
import {
  createInvoice,
  fetchInvoiceDetail,
  updateInvoiceDraft,
} from '../services/invoiceService';
import { normalizeApiError } from '../services/api';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatQuantity } from '../utils/formatters';
import { getTodayDateStr, isNotFutureDate, isValidDateStr } from '../utils/validators';

function computeBillingPreview(items, supplyType, isTaxInclusive, discountType, discountValue, autoRoundOff) {
  let subtotal = 0;
  let itemDiscount = 0;
  let taxableTotal = 0;
  let cgstTotal = 0;
  let sgstTotal = 0;
  let igstTotal = 0;
  let lineTotalSum = 0;

  for (const row of items) {
    const qty = Number(row.quantity || 0);
    const price = Number(row.unit_price || 0);
    const discPct = Number(row.discount_percent || 0);
    const gstRate = row.tax_type === 'taxable' ? Number(row.gst_rate || 0) : 0;

    const gross = qty * price;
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
    itemDiscount += disc;
    taxableTotal += taxable;
    if (supplyType === 'inter_state') {
      igstTotal += tax;
    } else {
      cgstTotal += tax / 2;
      sgstTotal += tax / 2;
    }
    lineTotalSum += lineTotal;
  }

  let invDiscount = 0;
  const dv = Number(discountValue || 0);
  if (discountType === 'percent' && dv > 0) {
    invDiscount = lineTotalSum * (Math.min(100, dv) / 100);
  } else if (discountType === 'flat' && dv > 0) {
    invDiscount = Math.min(lineTotalSum, dv);
  }

  const afterDisc = Math.max(0, lineTotalSum - invDiscount);
  const roundOff = autoRoundOff ? Math.round(afterDisc) - afterDisc : 0;
  const grandTotal = afterDisc + roundOff;

  return {
    subtotal,
    discountTotal: itemDiscount + invDiscount,
    taxableTotal,
    cgstTotal,
    sgstTotal,
    igstTotal,
    roundOff,
    grandTotal,
  };
}

export default function BillingPage() {
  const [searchParams] = useSearchParams();
  const draftId = searchParams.get('draft');
  const customerIdParam = searchParams.get('customerId');
  const navigate = useNavigate();
  const addToast = useToastStore((s) => s.addToast);

  const [customers, setCustomers] = useState([]);
  const [products, setProducts] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [saving, setSaving] = useState(false);
  const [submitError, setSubmitError] = useState('');
  const [customerSearch, setCustomerSearch] = useState('');
  const [customerDropdownOpen, setCustomerDropdownOpen] = useState(false);
  const customerBoxRef = useRef(null);

  const [form, setForm] = useState({
    customer_id: '',
    invoice_date: getTodayDateStr(),
    due_date: '',
    supply_type: 'intra_state',
    is_tax_inclusive: false,
    auto_round_off: false,
    discount_type: 'none',
    discount_value: '0.00',
    notes: '',
    items: [],
  });

  const loadData = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [custRes, prodRes] = await Promise.all([
        fetchCustomers({ page: 1, per_page: 100, is_active: '1' }),
        fetchProducts({ page: 1, per_page: 100, is_active: '1' }),
      ]);
      const custList = custRes.items || [];
      const prodList = prodRes.items || [];
      setCustomers(custList);
      setProducts(prodList);

      if (draftId) {
        const d = await fetchInvoiceDetail(draftId);
        setForm({
          customer_id: d.customer_id ? String(d.customer_id) : '',
          invoice_date: d.invoice_date,
          due_date: d.due_date || '',
          supply_type: d.supply_type || 'intra_state',
          is_tax_inclusive: Boolean(d.is_tax_inclusive),
          auto_round_off: Number(d.round_off) !== 0,
          discount_type: d.discount_type || 'none',
          discount_value: String(d.discount_value || '0.00'),
          notes: d.notes || '',
          items: (d.items || []).map((it) => ({
            product_id: String(it.product_id),
            variant_id: it.variant_id ? String(it.variant_id) : '',
            quantity: String(Math.round(Number(it.quantity || 1))),
            unit_price: String(it.unit_price),
            discount_percent: String(it.discount_percent),
            gst_rate: String(it.gst_rate),
            tax_type: it.tax_type || 'taxable',
          })),
        });
      } else {
        if (customerIdParam && custList.some((c) => String(c.id) === String(customerIdParam))) {
          setForm((prev) => ({ ...prev, customer_id: String(customerIdParam) }));
        }
        if (prodList.length > 0) {
        const first = prodList[0];
        const firstVars = first.variants || [];
        const firstVar = firstVars.find((v) => Number(v.current_stock) > 0) || firstVars[0];
        setForm((prev) =>
          prev.items.length > 0
            ? prev
            : {
                ...prev,
                items: [
                  {
                    product_id: String(first.id),
                    variant_id: firstVar ? String(firstVar.id) : '',
                    quantity: '1',
                    unit_price: String(first.selling_price),
                    discount_percent: '0.00',
                    gst_rate: String(first.gst_rate),
                    tax_type: first.tax_type || 'taxable',
                  },
                ],
              }
        );
        }
      }
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [draftId, customerIdParam]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  useEffect(() => {
    const handleOutside = (e) => {
      if (customerBoxRef.current && !customerBoxRef.current.contains(e.target)) {
        setCustomerDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const addItemRow = () => {
    if (products.length === 0) return;
    const first = products[0];
    const firstVars = first.variants || [];
    const firstVar = firstVars.find((v) => Number(v.current_stock) > 0) || firstVars[0];
    setForm((prev) => ({
      ...prev,
      items: [
        ...prev.items,
        {
          product_id: String(first.id),
          variant_id: firstVar ? String(firstVar.id) : '',
          quantity: '1',
          unit_price: String(firstVar?.selling_price ?? first.selling_price),
          discount_percent: '0.00',
          gst_rate: String(first.gst_rate),
          tax_type: first.tax_type || 'taxable',
        },
      ],
    }));
  };

  const handleProductChange = (idx, productId) => {
    const prod = products.find((p) => String(p.id) === String(productId));
    const vars = prod?.variants || [];
    const bestVar = vars.find((v) => Number(v.current_stock) > 0) || vars[0];
    setForm((prev) => {
      const next = [...prev.items];
      next[idx] = {
        ...next[idx],
        product_id: productId,
        variant_id: bestVar ? String(bestVar.id) : '',
        unit_price: prod ? String(bestVar?.selling_price ?? prod.selling_price) : next[idx].unit_price,
        gst_rate: prod ? String(prod.gst_rate) : next[idx].gst_rate,
        tax_type: prod ? prod.tax_type : 'taxable',
      };
      return { ...prev, items: next };
    });
  };

  const handleFieldChange = (idx, field, value) => {
    setForm((prev) => {
      const next = [...prev.items];
      const updated = { ...next[idx], [field]: value };
      if (field === 'variant_id') {
        const prod = products.find((p) => String(p.id) === String(updated.product_id));
        const selVar = (prod?.variants || []).find((v) => String(v.id) === String(value));
        if (prod) {
          updated.unit_price = String(selVar?.selling_price ?? prod.selling_price);
        }
      }
      next[idx] = updated;
      return { ...prev, items: next };
    });
  };

  const handleSubmit = async (targetStatus) => {
    if (!form.customer_id) {
      setSubmitError('Please select a customer.');
      return;
    }
    if (!isNotFutureDate(form.invoice_date)) {
      setSubmitError('Invoice date must be a valid date and cannot be in the future.');
      return;
    }
    if (form.due_date) {
      if (!isValidDateStr(form.due_date) || form.due_date < form.invoice_date) {
        setSubmitError('Due date cannot be earlier than the invoice date.');
        return;
      }
    }
    if (form.items.length === 0) {
      setSubmitError('Please add at least one product item.');
      return;
    }

    for (const it of form.items) {
      if (!it.product_id) {
        setSubmitError('Please select a product for every invoice item.');
        return;
      }
      const prod = products.find((p) => String(p.id) === String(it.product_id));
      const qtyNum = Number(it.quantity);
      if (!Number.isInteger(qtyNum) || qtyNum <= 0) {
        setSubmitError(
          `Quantity for ${prod?.name || 'selected item'} must be a whole number (1 or greater).`
        );
        return;
      }
      if (targetStatus === 'finalized') {
        const vars = prod?.variants || [];
        const selVar = vars.find((v) => String(v.id) === String(it.variant_id)) || vars[0];
        if (selVar && qtyNum > Number(selVar.current_stock || 0)) {
          setSubmitError(
            `Insufficient stock for ${prod?.name} (${selVar.size} / ${selVar.colour}). Available: ${formatQuantity(selVar.current_stock)}.`
          );
          return;
        }
      }
    }

    setSaving(true);
    setSubmitError('');

    const payload = {
      customer_id: form.customer_id ? Number(form.customer_id) : null,
      invoice_date: form.invoice_date,
      due_date: form.due_date || null,
      supply_type: form.supply_type,
      is_tax_inclusive: form.is_tax_inclusive,
      auto_round_off: form.auto_round_off,
      discount_type: form.discount_type,
      discount_value: Number(form.discount_value || 0).toFixed(2),
      status: targetStatus,
      notes: form.notes || null,
      items: form.items.map((it) => ({
        product_id: Number(it.product_id),
        variant_id: it.variant_id ? Number(it.variant_id) : null,
        quantity: Number(it.quantity),
        unit_price: Number(it.unit_price || 0).toFixed(2),
        discount_percent: Number(it.discount_percent || 0).toFixed(2),
        gst_rate: Number(it.gst_rate || 0).toFixed(2),
      })),
    };

    try {
      if (draftId) {
        await updateInvoiceDraft(draftId, payload);
        addToast({ title: 'Draft invoice updated', variant: 'success' });
      } else {
        await createInvoice(payload);
        addToast({
          title:
            targetStatus === 'draft'
              ? 'Draft invoice saved'
              : 'Invoice finalized and inventory deducted',
          variant: 'success',
        });
        if (targetStatus === 'finalized') {
          window.dispatchEvent(new Event('inventory-updated'));
        }
      }
      navigate('/invoices');
    } catch (err) {
      setSubmitError(normalizeApiError(err).message);
    } finally {
      setSaving(false);
    }
  };

  const selectedCustomer = customers.find(
    (c) => String(c.id) === String(form.customer_id)
  );
  const trimmedCustQuery = customerSearch.trim().toLowerCase();
  const filteredCustomers = trimmedCustQuery
    ? customers.filter(
        (c) =>
          String(c.name || '').toLowerCase().includes(trimmedCustQuery) ||
          String(c.phone || '').toLowerCase().includes(trimmedCustQuery) ||
          String(c.gstin || '').toLowerCase().includes(trimmedCustQuery)
      )
    : customers;
  const hasExactCustomerMatch =
    trimmedCustQuery !== '' &&
    customers.some((c) => String(c.name || '').trim().toLowerCase() === trimmedCustQuery);
  const preview = computeBillingPreview(
    form.items,
    form.supply_type,
    form.is_tax_inclusive,
    form.discount_type,
    form.discount_value,
    form.auto_round_off
  );

  if (loading) {
    return (
      <div className="py-12 text-center">
        <LoadingSpinner label="Loading billing workspace..." />
      </div>
    );
  }

  if (error) {
    return <ErrorState description={error} onRetry={loadData} />;
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title={draftId ? 'Edit Draft Invoice' : 'Billing / Create Invoice'}
        description="Create GST-compliant sales invoices with automatic stock deduction on finalization."
        actions={
          <>
            <Button
              variant="outline"
              size="md"
              loading={saving}
              onClick={() => handleSubmit('draft')}
            >
              Save Draft
            </Button>
            {!draftId && (
              <Button
                size="md"
                loading={saving}
                onClick={() => handleSubmit('finalized')}
              >
                <Receipt className="h-4 w-4" />
                Finalize Invoice
              </Button>
            )}
          </>
        }
      />

      {submitError && (
        <div className="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">
          {submitError}
        </div>
      )}

      <div className="grid gap-6 lg:grid-cols-3">
        <div className="space-y-6 lg:col-span-2">
          {/* Customer & Invoice Details */}
          <Card>
            <CardHeader>
              <CardTitle>Customer &amp; Invoice Details</CardTitle>
              <Link
                to="/customers"
                className="text-xs font-medium text-[var(--accent-text)] hover:underline"
              >
                Manage Customers →
              </Link>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="grid gap-4 sm:grid-cols-3">
                <div ref={customerBoxRef} className="relative space-y-1.5">
                  <label className="block text-xs font-semibold text-[var(--text-primary)]/90">
                    Customer <span className="text-rose-500">*</span>
                  </label>
                  <div className="relative flex items-center">
                    <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
                    <input
                      type="text"
                      value={
                        customerDropdownOpen
                          ? customerSearch
                          : selectedCustomer
                          ? `${selectedCustomer.name}${selectedCustomer.phone ? ` (${selectedCustomer.phone})` : ''}`
                          : ''
                      }
                      onFocus={() => {
                        setCustomerSearch(selectedCustomer ? selectedCustomer.name : '');
                        setCustomerDropdownOpen(true);
                      }}
                      onChange={(e) => {
                        setCustomerSearch(e.target.value);
                        setCustomerDropdownOpen(true);
                      }}
                      placeholder="Search or select customer..."
                      className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-8 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
                    />
                    {(form.customer_id || customerSearch) && (
                      <button
                        type="button"
                        aria-label="Clear customer"
                        onClick={() => {
                          setForm((f) => ({ ...f, customer_id: '' }));
                          setCustomerSearch('');
                          setCustomerDropdownOpen(true);
                        }}
                        className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
                      >
                        <X className="h-3.5 w-3.5" />
                      </button>
                    )}
                  </div>
                  {customerDropdownOpen && (
                    <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-60 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
                      {filteredCustomers.map((c) => (
                        <button
                          key={c.id}
                          type="button"
                          onClick={() => {
                            setForm((f) => ({ ...f, customer_id: String(c.id) }));
                            setCustomerSearch(c.name);
                            setCustomerDropdownOpen(false);
                          }}
                          className={`flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-[var(--bg-hover)] ${
                            String(form.customer_id) === String(c.id)
                              ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                              : 'text-[var(--text-primary)]'
                          }`}
                        >
                          <span className="truncate font-medium">{c.name}</span>
                          {c.phone && (
                            <span className="ml-2 shrink-0 text-[11px] text-[var(--text-muted)]">
                              {c.phone}
                            </span>
                          )}
                        </button>
                      ))}
                      {filteredCustomers.length === 0 && (
                        <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
                          No matching customer found.
                        </div>
                      )}
                      {!hasExactCustomerMatch && (
                        <button
                          type="button"
                          onClick={() => {
                            const nameParam = customerSearch.trim();
                            setCustomerDropdownOpen(false);
                            navigate(
                              nameParam
                                ? `/customers?new=1&name=${encodeURIComponent(nameParam)}&returnTo=/billing`
                                : '/customers?new=1&returnTo=/billing'
                            );
                          }}
                          className="flex w-full items-center gap-2 border-t border-[var(--border-color)] px-3 py-2 text-left text-xs font-semibold text-[var(--accent-text)] hover:bg-[var(--bg-hover)]"
                        >
                          <UserPlus className="h-3.5 w-3.5 shrink-0" />
                          <span>
                            {customerSearch.trim()
                              ? `Add "${customerSearch.trim()}" as New Customer`
                              : 'Add New Customer'}
                          </span>
                        </button>
                      )}
                    </div>
                  )}
                </div>
                <Input
                  label="Invoice Date"
                  type="date"
                  required
                  max={getTodayDateStr()}
                  value={form.invoice_date}
                  onChange={(e) => setForm((f) => ({ ...f, invoice_date: e.target.value }))}
                />
                <Input
                  label="Due Date"
                  type="date"
                  min={form.invoice_date || undefined}
                  value={form.due_date}
                  onChange={(e) => setForm((f) => ({ ...f, due_date: e.target.value }))}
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
                <div className="flex items-end pb-2">
                  <Checkbox
                    label="Tax Inclusive Prices"
                    checked={form.is_tax_inclusive}
                    onChange={(e) =>
                      setForm((f) => ({ ...f, is_tax_inclusive: e.target.checked }))
                    }
                  />
                </div>
                <div className="flex items-end pb-2">
                  <Checkbox
                    label="Auto Round-off"
                    checked={form.auto_round_off}
                    onChange={(e) =>
                      setForm((f) => ({ ...f, auto_round_off: e.target.checked }))
                    }
                  />
                </div>
              </div>

              {selectedCustomer && (
                <div className="rounded-lg bg-[var(--bg-subtle)]/60 px-3 py-2 text-xs text-[var(--text-secondary)]">
                  <strong>{selectedCustomer.name}</strong> · GSTIN:{' '}
                  {selectedCustomer.gstin || 'Unregistered'} · State:{' '}
                  {selectedCustomer.state_name || 'N/A'} ·{' '}
                  {selectedCustomer.billing_address || 'No billing address'}
                </div>
              )}
            </CardContent>
          </Card>

          {/* Line Items */}
          <Card>
            <CardHeader>
              <CardTitle>Invoice Items</CardTitle>
              <Button
                variant="outline"
                size="sm"
                onClick={addItemRow}
                disabled={products.length === 0}
              >
                <Plus className="h-3.5 w-3.5" />
                Add Item
              </Button>
            </CardHeader>
            <CardContent className="space-y-3">
              {form.items.length === 0 ? (
                <p className="py-6 text-center text-xs text-[var(--text-muted)]">
                  No active products available or added.
                </p>
              ) : (
                form.items.map((item, idx) => {
                  const prod = products.find((p) => String(p.id) === String(item.product_id));
                  const vars = prod?.variants || [];
                  const selVar = vars.find((v) => String(v.id) === String(item.variant_id)) || vars[0];
                  const availStock = selVar ? Number(selVar.current_stock) : Number(prod?.current_stock || 0);
                  const overStock = Number(item.quantity || 0) > availStock;
                  return (
                    <div
                      key={idx}
                      className="space-y-3 rounded-lg border border-[var(--border-strong)]/60 bg-[var(--bg-subtle)]/20 p-3.5"
                    >
                      <div className="grid items-start gap-3 sm:grid-cols-12">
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
                                onChange={(productId) => handleProductChange(idx, productId)}
                              />
                            </div>
                          </div>
                          {prod && (
                            <p className="mt-1.5 text-[11px] text-[var(--text-muted)]">
                              Total Stock: <span className="font-medium text-[var(--text-secondary)]">{formatQuantity(prod.current_stock)} {prod.unit_short_name}</span> · HSN: {prod.hsn_code || '—'}
                            </p>
                          )}
                        </div>
                        <div className="sm:col-span-6">
                          <VariantSearchSelect
                            variants={vars}
                            value={item.variant_id || (selVar ? String(selVar.id) : '')}
                            onChange={(variantId) => handleFieldChange(idx, 'variant_id', variantId)}
                          />
                          {selVar && (
                            <p className={`mt-1.5 text-[11px] ${overStock || availStock <= 0 ? 'font-semibold text-rose-600 dark:text-rose-400' : 'text-[var(--text-muted)]'}`}>
                              Variant Stock: {formatQuantity(availStock)} {prod?.unit_short_name}
                            </p>
                          )}
                        </div>
                        <div className="flex justify-end sm:col-span-1 sm:pt-6">
                          <IconButton
                            label="Remove item"
                            size="sm"
                            onClick={() =>
                              setForm((f) => ({
                                ...f,
                                items: f.items.filter((_, i) => i !== idx),
                              }))
                            }
                          >
                            <Trash2 className="h-4 w-4 text-rose-500" />
                          </IconButton>
                        </div>
                      </div>

                      <div className="grid grid-cols-2 gap-3 border-t border-[var(--border-color)]/70 pt-3 sm:grid-cols-4">
                        <Input
                          label="Qty (pcs)"
                          type="number"
                          min="1"
                          step="1"
                          wrapperClassName="min-w-0"
                          className="h-10 font-semibold tabular-nums"
                          value={item.quantity}
                          onChange={(e) => handleFieldChange(idx, 'quantity', e.target.value)}
                        />
                        <Input
                          label="Price (₹)"
                          type="number"
                          min="0"
                          step="0.01"
                          wrapperClassName="min-w-0"
                          className="h-10 tabular-nums"
                          value={item.unit_price}
                          onChange={(e) => handleFieldChange(idx, 'unit_price', e.target.value)}
                        />
                        <Input
                          label="Disc (%)"
                          type="number"
                          min="0"
                          max="100"
                          step="0.01"
                          wrapperClassName="min-w-0"
                          className="h-10 tabular-nums"
                          value={item.discount_percent}
                          onChange={(e) =>
                            handleFieldChange(idx, 'discount_percent', e.target.value)
                          }
                        />
                        <Input
                          label="GST (%)"
                          type="number"
                          min="0"
                          max="100"
                          step="0.01"
                          wrapperClassName="min-w-0"
                          className="h-10 tabular-nums"
                          value={item.gst_rate}
                          onChange={(e) => handleFieldChange(idx, 'gst_rate', e.target.value)}
                        />
                      </div>
                    </div>
                  );
                })
              )}
            </CardContent>
          </Card>
        </div>

        {/* Summary & Notes */}
        <div className="space-y-6">
          <Card>
            <CardHeader>
              <CardTitle>Invoice Summary</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="grid grid-cols-2 gap-3">
                <Select
                  label="Invoice Discount"
                  value={form.discount_type}
                  onChange={(e) => setForm((f) => ({ ...f, discount_type: e.target.value }))}
                  options={[
                    { value: 'none', label: 'None' },
                    { value: 'flat', label: 'Flat (₹)' },
                    { value: 'percent', label: 'Percent (%)' },
                  ]}
                />
                <Input
                  label="Discount Value"
                  type="number"
                  step="0.01"
                  disabled={form.discount_type === 'none'}
                  value={form.discount_value}
                  onChange={(e) => setForm((f) => ({ ...f, discount_value: e.target.value }))}
                />
              </div>

              <div className="space-y-2 border-t border-[var(--border-color)] pt-3 text-xs">
                <div className="flex justify-between">
                  <span className="text-[var(--text-muted)]">Subtotal</span>
                  <span>{formatCurrency(preview.subtotal)}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-[var(--text-muted)]">Discount</span>
                  <span>-{formatCurrency(preview.discountTotal)}</span>
                </div>
                <div className="flex justify-between">
                  <span className="text-[var(--text-muted)]">Taxable Amount</span>
                  <span>{formatCurrency(preview.taxableTotal)}</span>
                </div>
                {form.supply_type === 'intra_state' ? (
                  <>
                    <div className="flex justify-between">
                      <span className="text-[var(--text-muted)]">CGST</span>
                      <span>{formatCurrency(preview.cgstTotal)}</span>
                    </div>
                    <div className="flex justify-between">
                      <span className="text-[var(--text-muted)]">SGST</span>
                      <span>{formatCurrency(preview.sgstTotal)}</span>
                    </div>
                  </>
                ) : (
                  <div className="flex justify-between">
                    <span className="text-[var(--text-muted)]">IGST</span>
                    <span>{formatCurrency(preview.igstTotal)}</span>
                  </div>
                )}
                <div className="flex justify-between">
                  <span className="text-[var(--text-muted)]">Round Off</span>
                  <span>{formatCurrency(preview.roundOff)}</span>
                </div>
                <div className="flex justify-between border-t border-[var(--border-color)] pt-2 text-sm font-semibold text-[var(--text-primary)]">
                  <span>Grand Total</span>
                  <span>{formatCurrency(preview.grandTotal)}</span>
                </div>
              </div>

              <Textarea
                label="Invoice Notes"
                rows={3}
                value={form.notes}
                onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))}
                placeholder="Optional customer notes"
              />
            </CardContent>
          </Card>
        </div>
      </div>
    </div>
  );
}
