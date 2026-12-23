import { useCallback, useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useSearchParams } from 'react-router-dom';
import { Plus, Printer, Receipt, RotateCcw, Search, Trash2, UserPlus, X } from 'lucide-react';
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
import { fetchProducts, lookupVariantByBarcode } from '../services/inventoryService';
import {
  createInvoice,
  fetchInvoiceDetail,
  finalizeInvoice,
  printInvoiceDocument,
  updateInvoiceDraft,
} from '../services/invoiceService';
import { recordCustomerPayment } from '../services/financeService';
import { BillingSalesReturnModal } from '../components/BillingSalesReturnModal';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { mergeOrAddBillingItem, mergeRowOnVariantSelection } from '../utils/billingItems';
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
  const [walkInCustomer, setWalkInCustomer] = useState(!draftId && !customerIdParam);
  const [paymentMethod, setPaymentMethod] = useState('cash');
  const [amountReceived, setAmountReceived] = useState('0.00');
  const [amountReceivedOverridden, setAmountReceivedOverridden] = useState(false);
  const [salesReturnOpen, setSalesReturnOpen] = useState(false);
  const submitLockRef = useRef(false);
  const invoiceKeyRef = useRef(null);
  const paymentKeyRef = useRef(null);
  const savedInvoiceRef = useRef(null);
  const customerBoxRef = useRef(null);
  const itemsScrollRef = useRef(null);

  const [form, setForm] = useState({
    customer_id: '',
    invoice_date: getTodayDateStr(),
    due_date: getTodayDateStr(),
    supply_type: 'intra_state',
    is_tax_inclusive: false,
    auto_round_off: false,
    discount_type: 'none',
    discount_value: '0.00',
    notes: '',
    items: [],
  });

  useEffect(() => {
    if (!savedInvoiceRef.current) {
      invoiceKeyRef.current = null;
    }
  }, [form, walkInCustomer]);

  useEffect(() => {
    paymentKeyRef.current = null;
  }, [paymentMethod, amountReceived]);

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
        setWalkInCustomer(!d.customer_id);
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
          setWalkInCustomer(false);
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

  const [barcodeScanInput, setBarcodeScanInput] = useState('');
  const [barcodeScanning, setBarcodeScanning] = useState(false);
  const [scanStatus, setScanStatus] = useState(null);
  const barcodeInputRef = useRef(null);
  const barcodeScanLockRef = useRef(false);
  const lastScanRef = useRef({ code: '', time: 0 });
  const wedgeBufferRef = useRef('');
  const lastKeyTimeRef = useRef(0);
  const formRef = useRef(form);
  formRef.current = form;

  const processBarcodeScan = useCallback(async (rawCode) => {
    const code = String(rawCode || '').trim();
    if (!code || barcodeScanLockRef.current) return;

    const now = Date.now();
    if (lastScanRef.current.code === code && now - lastScanRef.current.time < 350) {
      return;
    }

    barcodeScanLockRef.current = true;
    setBarcodeScanning(true);
    setScanStatus(null);
    try {
      const v = await lookupVariantByBarcode(code);
      if (!v.product_is_active || !v.is_active) {
        const msg = `${v.product_name} (${v.size} / ${v.colour}) is disabled.`;
        setScanStatus({ type: 'error', text: msg });
        addToast({ title: 'Inactive variant', description: msg, variant: 'warning' });
        return;
      }
      if (Number(v.current_stock) <= 0) {
        const msg = `${v.product_name} (${v.size} / ${v.colour}) is out of stock (0 available).`;
        setScanStatus({ type: 'error', text: msg });
        addToast({ title: 'Out of stock', description: msg, variant: 'warning' });
        return;
      }

      const currentItems = formRef.current?.items || [];
      const incoming = {
        product_id: String(v.product_id),
        variant_id: String(v.variant_id),
        quantity: '1',
        unit_price: String(v.selling_price),
        discount_percent: '0.00',
        gst_rate: String(v.gst_rate ?? 0),
        tax_type: v.tax_type || 'taxable',
      };
      const outcome = mergeOrAddBillingItem(currentItems, incoming, Number(v.current_stock));
      if (!outcome.ok) {
        const blockedMsg = `Only ${v.current_stock} pcs available for ${v.product_name} (${v.size} / ${v.colour}).`;
        setScanStatus({ type: 'error', text: blockedMsg });
        addToast({ title: 'Insufficient stock', description: blockedMsg, variant: 'warning' });
        return;
      }

      setForm((prev) => {
        const res = mergeOrAddBillingItem(prev.items, incoming, Number(v.current_stock));
        return res.ok ? { ...prev, items: res.items } : prev;
      });

      lastScanRef.current = { code, time: Date.now() };
      setBarcodeScanInput('');
      const okText = `${v.product_name} · Size ${v.size} · ${v.colour} (Qty: ${outcome.quantity})`;
      setScanStatus({ type: 'success', text: okText });
      addToast({
        title: outcome.pricingConflict ? 'Added as separate row (different price)' : 'Added via barcode',
        description: okText,
        variant: outcome.pricingConflict ? 'info' : 'success',
      });
    } catch (err) {
      const msg = normalizeApiError(err).message;
      setScanStatus({ type: 'error', text: msg });
      addToast({ title: 'Barcode not found', description: msg, variant: 'error' });
    } finally {
      barcodeScanLockRef.current = false;
      setBarcodeScanning(false);
      setBarcodeScanInput('');
      requestAnimationFrame(() => {
        barcodeInputRef.current?.focus();
      });
    }
  }, [addToast]);

  const handleBarcodeScan = (e) => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    e.stopPropagation();
    const scannedValue = e.currentTarget?.value ?? barcodeScanInput;
    processBarcodeScan(scannedValue);
  };

  // Auto-focus barcode input once Billing page finishes loading
  useEffect(() => {
    if (!loading) {
      requestAnimationFrame(() => {
        barcodeInputRef.current?.focus();
      });
    }
  }, [loading]);

  // Global USB HID / Bluetooth keyboard-wedge listener when focus is outside normal inputs
  useEffect(() => {
    const onGlobalKeyDown = (e) => {
      if (e.ctrlKey || e.altKey || e.metaKey) return;
      const active = document.activeElement;
      const tag = active?.tagName?.toUpperCase();
      if (
        tag === 'INPUT' ||
        tag === 'TEXTAREA' ||
        tag === 'SELECT' ||
        active?.isContentEditable ||
        document.querySelector('[role="dialog"]')
      ) {
        return;
      }

      const now = Date.now();
      if (now - lastKeyTimeRef.current > 100) {
        wedgeBufferRef.current = '';
      }
      lastKeyTimeRef.current = now;

      if (e.key === 'Enter') {
        const buf = wedgeBufferRef.current.trim();
        wedgeBufferRef.current = '';
        if (buf.length >= 4) {
          e.preventDefault();
          processBarcodeScan(buf);
        }
        return;
      }

      if (e.key.length === 1) {
        wedgeBufferRef.current += e.key;
      }
    };

    window.addEventListener('keydown', onGlobalKeyDown);
    return () => window.removeEventListener('keydown', onGlobalKeyDown);
  }, [processBarcodeScan]);

  const addItemRow = () => {
    setForm((prev) => ({
      ...prev,
      items: [
        ...prev.items,
        {
          product_id: '',
          variant_id: '',
          quantity: '1',
          unit_price: '0.00',
          discount_percent: '0.00',
          gst_rate: '0',
          tax_type: 'taxable',
        },
      ],
    }));
    requestAnimationFrame(() => {
      if (itemsScrollRef.current) {
        itemsScrollRef.current.scrollTo({
          top: itemsScrollRef.current.scrollHeight,
          behavior: 'smooth',
        });
      }
    });
  };

  const applyMergedSelection = (idx, updatedRow, prod, selVar) => {
    const availStock = selVar ? Number(selVar.current_stock) : Number(prod?.current_stock || 0);
    const previewOutcome = mergeRowOnVariantSelection(formRef.current?.items || [], idx, updatedRow, availStock);
    if (!previewOutcome.ok) {
      addToast({
        title: 'Insufficient stock',
        description: `Only ${availStock} pcs available for ${prod?.name || 'item'}${selVar ? ` (${selVar.size} / ${selVar.colour})` : ''}.`,
        variant: 'warning',
      });
      return;
    }
    setForm((prev) => {
      const outcome = mergeRowOnVariantSelection(prev.items, idx, updatedRow, availStock);
      return outcome.ok ? { ...prev, items: outcome.items } : prev;
    });
    if (previewOutcome.merged) {
      addToast({
        title: 'Merged duplicate variant',
        description: `${prod?.name || 'Item'}${selVar ? ` (${selVar.size} / ${selVar.colour})` : ''} combined to Qty: ${previewOutcome.quantity}.`,
        variant: 'info',
      });
    } else if (previewOutcome.pricingConflict) {
      addToast({
        title: 'Kept as separate row',
        description: 'Same variant has a different unit price or discount.',
        variant: 'info',
      });
    }
  };

  const handleProductChange = (idx, productId) => {
    const prod = products.find((p) => String(p.id) === String(productId));
    const vars = prod?.variants || [];
    const bestVar = vars.find((v) => Number(v.current_stock) > 0) || vars[0];
    const currentRow = formRef.current?.items?.[idx] || {};
    const updatedRow = {
      ...currentRow,
      product_id: productId,
      variant_id: bestVar ? String(bestVar.id) : '',
      unit_price: prod ? String(bestVar?.selling_price ?? prod.selling_price) : currentRow.unit_price,
      gst_rate: prod ? String(prod.gst_rate) : currentRow.gst_rate,
      tax_type: prod ? prod.tax_type : 'taxable',
    };
    applyMergedSelection(idx, updatedRow, prod, bestVar);
  };

  const handleFieldChange = (idx, field, value) => {
    if (field === 'variant_id') {
      const currentRow = formRef.current?.items?.[idx] || {};
      const prod = products.find((p) => String(p.id) === String(currentRow.product_id));
      const selVar = (prod?.variants || []).find((v) => String(v.id) === String(value));
      const updatedRow = {
        ...currentRow,
        variant_id: value,
        unit_price: prod ? String(selVar?.selling_price ?? prod.selling_price) : currentRow.unit_price,
      };
      applyMergedSelection(idx, updatedRow, prod, selVar);
      return;
    }

    setForm((prev) => {
      const next = [...prev.items];
      next[idx] = { ...next[idx], [field]: value };
      return { ...prev, items: next };
    });
  };

  const handleSubmit = async (targetStatus, shouldPrint = false) => {
    if (submitLockRef.current) return;

    if (!walkInCustomer && !form.customer_id) {
      setSubmitError('Please select a customer or choose Walk-in Customer (Direct Bill).');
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

    const receivedNum = Number(amountReceived || 0);
    if (amountReceived !== '' && (!Number.isFinite(receivedNum) || receivedNum < 0)) {
      setSubmitError('Amount received must be 0 or greater.');
      return;
    }
    if (targetStatus === 'finalized' && receivedNum > preview.grandTotal + 0.005) {
      setSubmitError('Amount received cannot exceed the Grand Total.');
      return;
    }

    submitLockRef.current = true;
    setSaving(true);
    setSubmitError('');

    const payload = {
      customer_id: walkInCustomer || !form.customer_id ? null : Number(form.customer_id),
      invoice_date: form.invoice_date,
      due_date: form.due_date || null,
      supply_type: form.supply_type,
      is_tax_inclusive: form.is_tax_inclusive,
      auto_round_off: form.auto_round_off,
      discount_type: form.discount_type,
      discount_value: Number(form.discount_value || 0).toFixed(2),
      status: draftId ? 'draft' : targetStatus,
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
      // If this invoice was already created/finalized in this session (e.g. Print failed and user retried), reuse it
      if (savedInvoiceRef.current?.id) {
        if (shouldPrint) {
          const printRes = await printInvoiceDocument(savedInvoiceRef.current.id);
          if (printRes && printRes.success === false && printRes.error) {
            addToast({ title: 'Print notice', description: printRes.error, variant: 'warning' });
            return;
          }
        }
        navigate('/invoices');
        return;
      }

      let savedInvoiceId = draftId ? Number(draftId) : null;
      let savedTotal = preview.grandTotal;
      let recoveredNotice = '';

      if (draftId) {
        const updRes = await updateInvoiceDraft(draftId, payload);
        savedInvoiceId = Number(updRes?.data?.id || draftId);
        if (targetStatus === 'finalized') {
          const { result: finRes, replayed, recoveredMessage } = await executeIdempotentRequest({
            keyRef: invoiceKeyRef,
            prefix: 'inv_fin',
            fn: (key) => finalizeInvoice(savedInvoiceId, key),
            alreadyCommittedMessage: 'This invoice has already been finalized.',
          });
          savedTotal = Number(finRes?.data?.total_amount ?? savedTotal);
          if (replayed && recoveredMessage) recoveredNotice = recoveredMessage;
          addToast({
            title: recoveredNotice || 'Draft finalized and inventory deducted',
            variant: 'success',
          });
          window.dispatchEvent(new Event('inventory-updated'));
        } else {
          addToast({ title: 'Draft invoice updated', variant: 'success' });
        }
      } else {
        const { result: createRes, replayed, recoveredMessage } = await executeIdempotentRequest({
          keyRef: invoiceKeyRef,
          prefix: 'inv',
          fn: (key) => createInvoice(payload, key),
          alreadyCommittedMessage: 'This invoice has already been created.',
        });
        savedInvoiceId = Number(createRes?.data?.id);
        savedTotal = Number(createRes?.data?.total_amount ?? savedTotal);
        if (replayed && recoveredMessage) recoveredNotice = recoveredMessage;
        addToast({
          title:
            recoveredNotice ||
            (targetStatus === 'draft'
              ? 'Draft invoice saved'
              : 'Invoice finalized and inventory deducted'),
          variant: 'success',
        });
        if (targetStatus === 'finalized') {
          window.dispatchEvent(new Event('inventory-updated'));
        }
      }

      if (savedInvoiceId && targetStatus === 'finalized') {
        savedInvoiceRef.current = { id: savedInvoiceId, total: savedTotal };
      }

      if (targetStatus === 'finalized' && savedInvoiceId && receivedNum > 0) {
        const cappedAmount = Math.min(receivedNum, savedTotal);
        if (cappedAmount > 0) {
          await executeIdempotentRequest({
            keyRef: paymentKeyRef,
            prefix: 'pay',
            fn: (key) =>
              recordCustomerPayment(
                {
                  invoice_id: savedInvoiceId,
                  payment_date: form.invoice_date,
                  amount: cappedAmount.toFixed(2),
                  payment_method: paymentMethod,
                  notes: 'Recorded at billing',
                },
                key
              ),
            alreadyCommittedMessage: 'This payment was already recorded.',
          });
        }
      }

      if (shouldPrint && savedInvoiceId) {
        const printRes = await printInvoiceDocument(savedInvoiceId);
        if (printRes && printRes.success === false && printRes.error) {
          addToast({
            title: 'Print notice — invoice was saved',
            description: `${printRes.error} Click Print Bill again to retry printing without creating a duplicate invoice.`,
            variant: 'warning',
          });
          return;
        }
      }

      navigate('/invoices');
    } catch (err) {
      setSubmitError(normalizeApiError(err).message);
    } finally {
      submitLockRef.current = false;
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

  useEffect(() => {
    if (!amountReceivedOverridden) {
      setAmountReceived(preview.grandTotal > 0 ? preview.grandTotal.toFixed(2) : '0.00');
    }
  }, [preview.grandTotal, amountReceivedOverridden]);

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
                  <div className="flex items-center justify-between gap-2">
                    <label className="block text-xs font-semibold text-[var(--text-primary)]/90">
                      Customer {!walkInCustomer && <span className="text-rose-500">*</span>}
                    </label>
                    <button
                      type="button"
                      onClick={() => {
                        const next = !walkInCustomer;
                        setWalkInCustomer(next);
                        if (next) {
                          setForm((f) => ({ ...f, customer_id: '' }));
                          setCustomerSearch('');
                          setCustomerDropdownOpen(false);
                        }
                      }}
                      className={`rounded px-2 py-0.5 text-[11px] font-semibold transition-colors ${
                        walkInCustomer
                          ? 'bg-[var(--accent)] text-white'
                          : 'bg-[var(--bg-subtle)] text-[var(--accent-text)] hover:bg-[var(--bg-hover)]'
                      }`}
                    >
                      {walkInCustomer ? 'Walk-in Active' : 'Walk-in / Direct Bill'}
                    </button>
                  </div>
                  {walkInCustomer ? (
                    <div className="flex h-9 items-center justify-between rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/60 px-3 text-xs font-medium text-[var(--text-primary)]">
                      <span>Walk-in Customer (Direct Bill)</span>
                      <button
                        type="button"
                        onClick={() => setWalkInCustomer(false)}
                        className="text-[11px] font-semibold text-[var(--accent-text)] hover:underline"
                      >
                        Select Customer
                      </button>
                    </div>
                  ) : (
                  <>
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
                  </>
                  )}
                  {!walkInCustomer && customerDropdownOpen && (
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
            <CardHeader className="sticky top-0 z-20 flex-wrap items-center justify-between gap-2 rounded-t-xl bg-[var(--bg-surface)]">
              <CardTitle>Invoice Items</CardTitle>
              <div className="flex flex-wrap items-center gap-2">
                <input
                  ref={barcodeInputRef}
                  type="text"
                  value={barcodeScanInput}
                  readOnly={barcodeScanning}
                  onChange={(e) => setBarcodeScanInput(e.target.value)}
                  onKeyDown={handleBarcodeScan}
                  aria-label="Barcode scanner input"
                  placeholder="Scan barcode or enter ID (e.g. BC000001) + Enter"
                  className="h-8 w-56 sm:w-64 rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2.5 text-xs text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none"
                />
                <Button
                  variant="outline"
                  size="sm"
                  onClick={addItemRow}
                  disabled={products.length === 0}
                >
                  <Plus className="h-3.5 w-3.5" />
                  Add Product
                </Button>
              </div>
            </CardHeader>
            <CardContent className="space-y-3">
              {scanStatus && (
                <div
                  className={`rounded-md border px-3 py-1.5 text-xs ${
                    scanStatus.type === 'error'
                      ? 'border-rose-300 bg-rose-50 text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-300'
                      : 'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-300'
                  }`}
                >
                  {scanStatus.text}
                </div>
              )}
              {form.items.length === 0 ? (
                <p className="py-6 text-center text-xs text-[var(--text-muted)]">
                  No active products available or added.
                </p>
              ) : (
                <div
                  ref={itemsScrollRef}
                  className="max-h-[58vh] space-y-3 overflow-y-auto pr-1 pb-2"
                >
                  {form.items.map((item, idx) => {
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
                })}
                </div>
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
                <div className="flex justify-between border-t border-[var(--border-color)] pt-2 text-base font-bold text-[var(--text-primary)]">
                  <span>Grand Total</span>
                  <span className="tabular-nums">{formatCurrency(preview.grandTotal)}</span>
                </div>
              </div>

              {/* Payment & Quick Actions */}
              <div className="space-y-3 border-t border-[var(--border-color)] pt-3">
                <div className="grid grid-cols-2 gap-2.5">
                  <Select
                    label="Payment Method"
                    value={paymentMethod}
                    onChange={(e) => setPaymentMethod(e.target.value)}
                    options={[
                      { value: 'cash', label: 'Cash' },
                      { value: 'upi', label: 'UPI' },
                      { value: 'card', label: 'Card' },
                      { value: 'bank_transfer', label: 'Bank Transfer' },
                      { value: 'cheque', label: 'Cheque' },
                    ]}
                  />
                  <div className="space-y-1.5">
                    <div className="flex items-center justify-between">
                      <label className="block text-xs font-semibold text-[var(--text-primary)]/90">
                        Received (₹)
                      </label>
                      <button
                        type="button"
                        onClick={() => {
                          setAmountReceivedOverridden(false);
                          setAmountReceived(preview.grandTotal.toFixed(2));
                        }}
                        className="text-[11px] font-semibold text-[var(--accent-text)] hover:underline"
                      >
                        {amountReceivedOverridden ? 'Reset Full' : 'Full'}
                      </button>
                    </div>
                    <input
                      type="number"
                      min="0"
                      step="0.01"
                      placeholder="0.00"
                      value={amountReceived}
                      onChange={(e) => {
                        setAmountReceivedOverridden(true);
                        setAmountReceived(e.target.value);
                      }}
                      className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-3 text-right text-sm tabular-nums text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
                    />
                  </div>
                </div>
                <div className="flex items-center justify-between text-xs">
                  <span className="text-[var(--text-muted)]">Balance Due</span>
                  <span className="font-semibold tabular-nums text-[var(--text-primary)]">
                    {formatCurrency(Math.max(0, preview.grandTotal - Number(amountReceived || 0)))}
                  </span>
                </div>

                <div className="grid gap-2 pt-1">
                  <Button
                    type="button"
                    size="md"
                    className="w-full"
                    loading={saving}
                    onClick={() => handleSubmit('finalized', true)}
                  >
                    <Printer className="h-4 w-4" />
                    Print Bill
                  </Button>
                  <div className="grid grid-cols-2 gap-2">
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      loading={saving}
                      onClick={() => handleSubmit('finalized', false)}
                    >
                      <Receipt className="h-3.5 w-3.5" />
                      {draftId ? 'Finalize' : 'Create Invoice'}
                    </Button>
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      loading={saving}
                      onClick={() => handleSubmit('draft', false)}
                    >
                      Save Draft
                    </Button>
                  </div>
                </div>
              </div>

              <Textarea
                label="Invoice Notes"
                rows={2}
                value={form.notes}
                onChange={(e) => setForm((f) => ({ ...f, notes: e.target.value }))}
                placeholder="Optional customer notes"
              />

              <div className="border-t border-[var(--border-color)] pt-3">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  className="w-full"
                  onClick={() => setSalesReturnOpen(true)}
                >
                  <RotateCcw className="h-3.5 w-3.5" />
                  Sales Return
                </Button>
              </div>
            </CardContent>
          </Card>
        </div>
      </div>

      <BillingSalesReturnModal
        open={salesReturnOpen}
        onClose={() => setSalesReturnOpen(false)}
        onSuccess={() => loadData()}
      />
    </div>
  );
}
