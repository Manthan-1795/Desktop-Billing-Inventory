import { useEffect, useMemo, useRef, useState } from 'react';
import { RotateCcw, Search, X } from 'lucide-react';
import { Button, Checkbox, Input, LoadingSpinner, Modal, Select } from './ui';
import { fetchInvoiceDetail, fetchInvoices } from '../services/invoiceService';
import { createSalesReturn } from '../services/financeService';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate, formatQuantity } from '../utils/formatters';
import { formatVariantLabel } from '../utils/clothingVariants';
import { getTodayDateStr, isNotFutureDate } from '../utils/validators';

const REFUND_METHOD_OPTIONS = [
  { value: 'credit_note', label: 'Credit Note (Adjust Balance)' },
  { value: 'cash', label: 'Cash Refund' },
  { value: 'upi', label: 'UPI Refund' },
  { value: 'card', label: 'Card Refund' },
  { value: 'bank_transfer', label: 'Bank Transfer' },
  { value: 'none', label: 'No Refund' },
];

export function BillingSalesReturnModal({ open, onClose, onSuccess }) {
  const addToast = useToastStore((s) => s.addToast);
  const [invoices, setInvoices] = useState([]);
  const [loadingList, setLoadingList] = useState(false);
  const [loadingItems, setLoadingItems] = useState(false);
  const [searchQuery, setSearchQuery] = useState('');
  const [dropdownOpen, setDropdownOpen] = useState(false);
  const [selectedInvoiceId, setSelectedInvoiceId] = useState('');
  const [selectedInvoice, setSelectedInvoice] = useState(null);
  const [returnDate, setReturnDate] = useState(getTodayDateStr());
  const [refundMethod, setRefundMethod] = useState('credit_note');
  const [refundAmount, setRefundAmount] = useState('0.00');
  const [reason, setReason] = useState('');
  const [returnItems, setReturnItems] = useState([]);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const submitLockRef = useRef(false);
  const returnKeyRef = useRef(null);
  const searchBoxRef = useRef(null);

  useEffect(() => {
    const handleOutside = (e) => {
      if (searchBoxRef.current && !searchBoxRef.current.contains(e.target)) {
        setDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const loadInvoiceItems = async (invoiceId) => {
    if (!invoiceId) {
      setSelectedInvoice(null);
      setReturnItems([]);
      return;
    }
    setLoadingItems(true);
    setFormError('');
    try {
      const detail = await fetchInvoiceDetail(invoiceId);
      setSelectedInvoice(detail);
      setReturnItems(
        (detail?.items || []).map((it) => {
          const origQty = Number(it.quantity || 0);
          const alreadyReturned = Number(it.returned_quantity || 0);
          const remaining = Math.max(0, origQty - alreadyReturned);
          const unitRate = origQty > 0 ? Number(it.line_total || 0) / origQty : Number(it.unit_price || 0);
          return {
            item_id: it.id,
            product_name: it.product_name,
            size_snapshot: it.size_snapshot,
            colour_snapshot: it.colour_snapshot,
            orig_qty: origQty,
            already_returned: alreadyReturned,
            remaining_qty: remaining,
            unit_price: Number(it.unit_price || 0),
            effective_unit_total: unitRate,
            return_qty: '0',
            restock: true,
            unit_short_name: it.unit_short_name || 'pcs',
          };
        })
      );
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    } finally {
      setLoadingItems(false);
    }
  };

  useEffect(() => {
    if (!open) return;
    let cancelled = false;
    setFormError('');
    setReason('');
    setReturnDate(getTodayDateStr());
    setRefundMethod('credit_note');
    setRefundAmount('0.00');
    setSearchQuery('');
    setDropdownOpen(false);
    setLoadingList(true);

    fetchInvoices({ page: 1, per_page: 50, status: 'finalized' })
      .then(async (res) => {
        if (cancelled) return;
        const list = res?.items || [];
        setInvoices(list);
        const firstId = list[0] ? String(list[0].id) : '';
        setSelectedInvoiceId(firstId);
        if (firstId) {
          await loadInvoiceItems(firstId);
        } else {
          setSelectedInvoice(null);
          setReturnItems([]);
        }
      })
      .catch((err) => {
        if (!cancelled) setFormError(normalizeApiError(err).message);
      })
      .finally(() => {
        if (!cancelled) setLoadingList(false);
      });

    return () => {
      cancelled = true;
    };
  }, [open]);

  const invoiceLabel = (inv) =>
    `${inv.invoice_number} — ${inv.customer_name || inv.customer_name_snapshot || 'Walk-in Customer'}`;

  const filteredInvoices = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return invoices;
    return invoices.filter((inv) => {
      const text = `${inv.invoice_number || ''} ${inv.customer_name || inv.customer_name_snapshot || ''}`.toLowerCase();
      return text.includes(q);
    });
  }, [invoices, searchQuery]);

  const currentInvSummary = invoices.find((i) => String(i.id) === String(selectedInvoiceId));

  const estimatedReturnTotal = useMemo(() => {
    return returnItems.reduce((sum, it) => {
      const q = Math.max(0, Number(it.return_qty || 0));
      if (!Number.isFinite(q) || q <= 0) return sum;
      return sum + q * it.effective_unit_total;
    }, 0);
  }, [returnItems]);

  useEffect(() => {
    if (refundMethod === 'credit_note' || refundMethod === 'none') {
      setRefundAmount('0.00');
    } else {
      setRefundAmount(estimatedReturnTotal.toFixed(2));
    }
  }, [refundMethod, estimatedReturnTotal]);

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (submitLockRef.current) return;

    if (!selectedInvoiceId) {
      setFormError('Please select a finalized invoice.');
      return;
    }
    if (!isNotFutureDate(returnDate)) {
      setFormError('Return date must be valid and cannot be in the future.');
      return;
    }

    const activeItems = returnItems.filter((it) => Number(it.return_qty || 0) > 0);
    if (activeItems.length === 0) {
      setFormError('Enter a return quantity of at least 1 for one or more items.');
      return;
    }

    for (const it of activeItems) {
      const q = Number(it.return_qty);
      if (!Number.isInteger(q) || q <= 0) {
        setFormError(`Return quantity for ${it.product_name} must be a whole number.`);
        return;
      }
      if (q > it.remaining_qty) {
        setFormError(
          `Return quantity for ${it.product_name} (${q}) exceeds remaining eligible quantity (${it.remaining_qty}).`
        );
        return;
      }
    }

    submitLockRef.current = true;
    setSaving(true);
    setFormError('');
    try {
      const { result: res, recoveredMessage } = await executeIdempotentRequest({
        keyRef: returnKeyRef,
        prefix: 'sret',
        fn: (key) =>
          createSalesReturn(
            {
              invoice_id: Number(selectedInvoiceId),
              return_date: returnDate,
              refund_method: refundMethod,
              refund_amount: Number(refundAmount || 0).toFixed(2),
              reason: reason.trim() || null,
              items: activeItems.map((it) => ({
                invoice_item_id: it.item_id,
                quantity: Number(it.return_qty),
                restock: it.restock,
              })),
            },
            key
          ),
        alreadyCommittedMessage: 'This sales return was already recorded.',
      });
      const retNumber = res?.data?.return_number || 'Sales return';
      addToast({
        title: recoveredMessage || `${retNumber} recorded`,
        description: 'Inventory and customer balances have been updated.',
        variant: 'success',
      });
      window.dispatchEvent(new Event('inventory-updated'));
      onSuccess?.(res?.data);
      onClose();
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    } finally {
      submitLockRef.current = false;
      setSaving(false);
    }
  };

  return (
    <Modal
      open={open}
      onClose={onClose}
      title="Quick Sales Return"
      description="Search a finalized invoice and return eligible variant quantities without leaving Billing."
      size="lg"
      footer={
        <>
          <Button type="button" variant="outline" size="sm" onClick={onClose} disabled={saving}>
            Cancel
          </Button>
          <Button
            type="submit"
            form="billing-sales-return-form"
            size="sm"
            loading={saving}
            disabled={loadingList || loadingItems || !selectedInvoiceId}
          >
            <RotateCcw className="h-3.5 w-3.5" />
            Process Return ({formatCurrency(estimatedReturnTotal)})
          </Button>
        </>
      }
    >
      <form id="billing-sales-return-form" noValidate onSubmit={handleSubmit} className="space-y-4">
        {formError && (
          <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-300">
            {formError}
          </div>
        )}

        <div className="grid gap-3 sm:grid-cols-3">
          <div ref={searchBoxRef} className="relative space-y-1.5 sm:col-span-2">
            <label className="block text-xs font-semibold text-[var(--text-primary)]/90">
              Original Finalized Invoice <span className="text-rose-500">*</span>
            </label>
            <div className="relative flex items-center">
              <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
              <input
                type="text"
                value={
                  dropdownOpen
                    ? searchQuery
                    : currentInvSummary
                    ? invoiceLabel(currentInvSummary)
                    : searchQuery
                }
                onFocus={() => {
                  setSearchQuery('');
                  setDropdownOpen(true);
                }}
                onChange={(e) => {
                  setSearchQuery(e.target.value);
                  setDropdownOpen(true);
                }}
                placeholder="Search by invoice number (e.g. INV-...) or customer..."
                className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-8 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
              />
              {(selectedInvoiceId || searchQuery) && (
                <button
                  type="button"
                  aria-label="Clear selected invoice"
                  onClick={() => {
                    setSelectedInvoiceId('');
                    setSelectedInvoice(null);
                    setReturnItems([]);
                    setSearchQuery('');
                    setDropdownOpen(true);
                  }}
                  className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
                >
                  <X className="h-3.5 w-3.5" />
                </button>
              )}
            </div>

            {dropdownOpen && (
              <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
                {filteredInvoices.length === 0 ? (
                  <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
                    No matching finalized invoice found.
                  </div>
                ) : (
                  filteredInvoices.map((inv) => (
                    <button
                      key={inv.id}
                      type="button"
                      onClick={() => {
                        const idStr = String(inv.id);
                        setSelectedInvoiceId(idStr);
                        setSearchQuery(invoiceLabel(inv));
                        setDropdownOpen(false);
                        loadInvoiceItems(idStr);
                      }}
                      className={`flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-[var(--bg-hover)] ${
                        String(selectedInvoiceId) === String(inv.id)
                          ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                          : 'text-[var(--text-primary)]'
                      }`}
                    >
                      <span className="truncate font-medium">{invoiceLabel(inv)}</span>
                      <span className="ml-2 shrink-0 text-[11px] text-[var(--text-muted)]">
                        {formatDate(inv.invoice_date)} · {formatCurrency(inv.total_amount)}
                      </span>
                    </button>
                  ))
                )}
              </div>
            )}
          </div>

          <Input
            label="Return Date"
            type="date"
            required
            max={getTodayDateStr()}
            value={returnDate}
            onChange={(e) => setReturnDate(e.target.value)}
          />
        </div>

        {selectedInvoice && (
          <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-[var(--bg-subtle)]/60 px-3 py-2 text-xs text-[var(--text-secondary)]">
            <span>
              <strong>{selectedInvoice.invoice_number}</strong> ·{' '}
              {selectedInvoice.customer_name || selectedInvoice.customer_name_snapshot || 'Walk-in Customer'}
            </span>
            <span>
              Date: {formatDate(selectedInvoice.invoice_date)} · Total:{' '}
              <strong>{formatCurrency(selectedInvoice.total_amount)}</strong>
            </span>
          </div>
        )}

        <div className="max-h-64 space-y-2 overflow-y-auto rounded-lg border border-[var(--border-color)] p-3">
          {loadingList || loadingItems ? (
            <div className="py-6 text-center">
              <LoadingSpinner label="Loading invoice items..." />
            </div>
          ) : returnItems.length === 0 ? (
            <p className="py-4 text-center text-xs text-[var(--text-muted)]">
              Select a finalized invoice to view returnable items.
            </p>
          ) : (
            returnItems.map((it, idx) => {
              const qtyNum = Math.max(0, Number(it.return_qty || 0));
              const rowCredit = qtyNum * it.effective_unit_total;
              return (
                <div
                  key={it.item_id}
                  className="grid items-center gap-2 rounded-lg border border-[var(--border-color)]/70 bg-[var(--bg-subtle)]/20 p-2.5 sm:grid-cols-12"
                >
                  <div className="sm:col-span-5 text-xs">
                    <p className="font-semibold text-[var(--text-primary)]">{it.product_name}</p>
                    <p className="text-[11px] text-[var(--text-muted)]">
                      {formatVariantLabel(it.size_snapshot, it.colour_snapshot)
                        ? `${formatVariantLabel(it.size_snapshot, it.colour_snapshot)} · `
                        : ''}
                      Rate: {formatCurrency(it.unit_price)}
                    </p>
                    <p className="text-[11px] text-[var(--text-muted)]">
                      Sold: {formatQuantity(it.orig_qty)} · Returned: {formatQuantity(it.already_returned)} ·{' '}
                      <span className="font-semibold text-[var(--text-primary)]">
                        Eligible: {formatQuantity(it.remaining_qty)} {it.unit_short_name}
                      </span>
                    </p>
                  </div>
                  <div className="sm:col-span-3">
                    <Input
                      type="number"
                      min="0"
                      max={String(it.remaining_qty)}
                      step="1"
                      disabled={it.remaining_qty <= 0}
                      aria-label={`Return quantity for ${it.product_name}`}
                      value={it.return_qty}
                      onChange={(e) => {
                        const val = e.target.value;
                        setReturnItems((prev) =>
                          prev.map((row, i) => (i === idx ? { ...row, return_qty: val } : row))
                        );
                      }}
                    />
                  </div>
                  <div className="sm:col-span-2 text-right text-xs font-semibold tabular-nums text-[var(--text-primary)]">
                    {formatCurrency(rowCredit)}
                  </div>
                  <div className="sm:col-span-2 flex sm:justify-end">
                    <Checkbox
                      label="Restock"
                      checked={it.restock}
                      disabled={it.remaining_qty <= 0}
                      onChange={(e) => {
                        const checked = e.target.checked;
                        setReturnItems((prev) =>
                          prev.map((row, i) => (i === idx ? { ...row, restock: checked } : row))
                        );
                      }}
                    />
                  </div>
                </div>
              );
            })
          )}
        </div>

        <div className="grid gap-3 sm:grid-cols-3">
          <Select
            label="Refund / Adjustment Method"
            value={refundMethod}
            onChange={(e) => setRefundMethod(e.target.value)}
            options={REFUND_METHOD_OPTIONS}
          />
          <Input
            label="Refund Amount (₹)"
            type="number"
            min="0"
            step="0.01"
            disabled={refundMethod === 'credit_note' || refundMethod === 'none'}
            value={refundAmount}
            onChange={(e) => setRefundAmount(e.target.value)}
          />
          <Input
            label="Reason (Optional)"
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            placeholder="Size issue, damaged, etc."
          />
        </div>
      </form>
    </Modal>
  );
}
