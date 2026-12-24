import { useCallback, useEffect, useRef, useState } from 'react';
import { Eye, Plus, Search, X } from 'lucide-react';
import {
  Badge,
  Button,
  Checkbox,
  ErrorState,
  IconButton,
  Input,
  LoadingSpinner,
  Modal,
  PageHeader,
  Pagination,
  SearchInput,
  Table,
  Tabs,
} from '../components/ui';
import {
  createPurchaseReturn,
  createSalesReturn,
  fetchPurchaseReturnDetail,
  fetchPurchaseReturns,
  fetchSalesReturnDetail,
  fetchSalesReturns,
} from '../services/financeService';
import { fetchInvoiceDetail, fetchInvoices } from '../services/invoiceService';
import { fetchPurchaseDetail, fetchPurchases } from '../services/purchaseService';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate, formatQuantity } from '../utils/formatters';
import { getTodayDateStr } from '../utils/validators';
import { formatVariantLabel } from '../utils/clothingVariants';

export default function ReturnsPage() {
  const [tab, setTab] = useState('sales');
  const [rows, setRows] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [modalOpen, setModalOpen] = useState(false);
  const [docs, setDocs] = useState([]);
  const [selectedDocId, setSelectedDocId] = useState('');
  const [docSearch, setDocSearch] = useState('');
  const [docDropdownOpen, setDocDropdownOpen] = useState(false);
  const docBoxRef = useRef(null);
  const [returnItems, setReturnItems] = useState([]);
  const [returnDate, setReturnDate] = useState(getTodayDateStr());
  const [reason, setReason] = useState('');
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState('');
  const submitLockRef = useRef(false);
  const returnKeyRef = useRef(null);

  const [detailOpen, setDetailOpen] = useState(false);
  const [detail, setDetail] = useState(null);
  const addToast = useToastStore((s) => s.addToast);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = { page, per_page: 12, search: search || undefined };
      const res =
        tab === 'sales' ? await fetchSalesReturns(params) : await fetchPurchaseReturns(params);
      setRows(res.items || []);
      setPagination(res.pagination || { page: 1, total_pages: 1, total: 0 });
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [tab, page, search]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  useEffect(() => {
    const handleOutside = (e) => {
      if (docBoxRef.current && !docBoxRef.current.contains(e.target)) {
        setDocDropdownOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const loadSelectedDocItems = async (docId) => {
    if (!docId) {
      setReturnItems([]);
      return;
    }
    const d = tab === 'sales' ? await fetchInvoiceDetail(docId) : await fetchPurchaseDetail(docId);
    setReturnItems(
      (d?.items || []).map((it) => {
        const origQty = Number(it.quantity);
        const alreadyReturned = tab === 'sales' ? Number(it.returned_quantity || 0) : 0;
        const remaining = Math.max(0, origQty - alreadyReturned);
        return {
          item_id: it.id,
          product_name: it.product_name,
          size_snapshot: it.size_snapshot,
          colour_snapshot: it.colour_snapshot,
          max_qty: remaining,
          orig_qty: origQty,
          return_qty: '0',
          restock: true,
          unit_short_name: it.unit_short_name,
        };
      })
    );
  };

  const openModal = async () => {
    setFormError('');
    setReason('');
    setReturnDate(getTodayDateStr());
    try {
      const res =
        tab === 'sales'
          ? await fetchInvoices({ page: 1, per_page: 100, status: 'finalized' })
          : await fetchPurchases({ page: 1, per_page: 100, status: 'received' });
      const list = res.items || [];
      setDocs(list);
      const firstId = list[0] ? String(list[0].id) : '';
      setSelectedDocId(firstId);
      setDocSearch('');
      setDocDropdownOpen(false);
      await loadSelectedDocItems(firstId);
      setModalOpen(true);
    } catch (err) {
      addToast({ title: 'Unable to load records', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const handleSave = async (e) => {
    e.preventDefault();
    if (submitLockRef.current) return;
    const activeItems = returnItems.filter((it) => Number(it.return_qty || 0) > 0);
    if (!selectedDocId || activeItems.length === 0) {
      setFormError('Select a document and enter a positive return quantity for at least one item.');
      return;
    }
    for (const it of activeItems) {
      const q = Number(it.return_qty);
      if (!Number.isInteger(q) || q <= 0) {
        setFormError('Return quantities must be whole numbers greater than zero.');
        return;
      }
    }
    submitLockRef.current = true;
    setSaving(true);
    setFormError('');
    try {
      if (tab === 'sales') {
        const { recoveredMessage } = await executeIdempotentRequest({
          keyRef: returnKeyRef,
          prefix: 'sret',
          fn: (key) =>
            createSalesReturn(
              {
                invoice_id: Number(selectedDocId),
                return_date: returnDate,
                reason: reason || null,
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
        addToast({ title: recoveredMessage || 'Return recorded', variant: 'success' });
      } else {
        const { recoveredMessage } = await executeIdempotentRequest({
          keyRef: returnKeyRef,
          prefix: 'pret',
          fn: (key) =>
            createPurchaseReturn(
              {
                purchase_id: Number(selectedDocId),
                return_date: returnDate,
                reason: reason || null,
                items: activeItems.map((it) => ({
                  purchase_item_id: it.item_id,
                  quantity: Number(it.return_qty),
                })),
              },
              key
            ),
          alreadyCommittedMessage: 'This purchase return was already recorded.',
        });
        addToast({ title: recoveredMessage || 'Return recorded', variant: 'success' });
      }
      setModalOpen(false);
      loadData();
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    } finally {
      submitLockRef.current = false;
      setSaving(false);
    }
  };

  const openDetail = async (id) => {
    try {
      const d =
        tab === 'sales' ? await fetchSalesReturnDetail(id) : await fetchPurchaseReturnDetail(id);
      setDetail(d);
      setDetailOpen(true);
    } catch (err) {
      addToast({ title: 'Failed to load details', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Returns"
        description="Process sales returns (credit & restock) and purchase returns."
        actions={
          <Button size="md" onClick={openModal}>
            <Plus className="h-4 w-4" />
            {tab === 'sales' ? 'New Sales Return' : 'New Purchase Return'}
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
            { id: 'sales', label: 'Sales Returns' },
            { id: 'purchase', label: 'Purchase Returns' },
          ]}
        />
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
          placeholder="Search return #, invoice/purchase..."
          className="w-64"
        />
        </div>
      </PageHeader>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading returns..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadData} />
      ) : (
        <div className="space-y-4">
          <Table
            emptyMessage="No returns recorded yet."
            columns={[
              { key: 'return_number', header: 'Return #' },
              {
                key: 'doc',
                header: tab === 'sales' ? 'Invoice #' : 'Purchase #',
                render: (r) => (tab === 'sales' ? r.invoice_number : r.purchase_number),
              },
              {
                key: 'party',
                header: tab === 'sales' ? 'Customer' : 'Supplier',
                render: (r) => (tab === 'sales' ? r.customer_name : r.supplier_name),
              },
              { key: 'return_date', header: 'Date', render: (r) => formatDate(r.return_date) },
              {
                key: 'total_amount',
                header: 'Total Credit',
                align: 'right',
                render: (r) => <span className="font-medium">{formatCurrency(r.total_amount)}</span>,
              },
              {
                key: 'status',
                header: 'Status',
                render: (r) => <Badge variant="success">{r.status}</Badge>,
              },
              {
                key: 'actions',
                header: 'Actions',
                align: 'right',
                render: (r) => (
                  <IconButton label="View details" size="sm" onClick={() => openDetail(r.id)}>
                    <Eye className="h-3.5 w-3.5" />
                  </IconButton>
                ),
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
        title={tab === 'sales' ? 'New Sales Return' : 'New Purchase Return'}
        size="lg"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setModalOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="return-form" size="sm" loading={saving}>
              Record Return
            </Button>
          </>
        }
      >
        <form id="return-form" onSubmit={handleSave} className="space-y-4">
          {formError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {formError}
            </p>
          )}
          <div className="grid gap-4 sm:grid-cols-2">
            <div ref={docBoxRef} className="relative space-y-1.5">
              <label className="block text-xs font-semibold text-[var(--text-primary)]/90">
                {tab === 'sales' ? 'Finalized Invoice' : 'Received Purchase'}{' '}
                <span className="text-rose-500">*</span>
              </label>
              {(() => {
                const selectedDoc = docs.find((d) => String(d.id) === String(selectedDocId));
                const docLabel = (d) =>
                  tab === 'sales'
                    ? `${d.invoice_number} — ${d.customer_name}`
                    : `${d.purchase_number} — ${d.supplier_name}`;
                const q = docSearch.trim().toLowerCase();
                const filteredDocs = q
                  ? docs.filter((d) => {
                      const num = String(tab === 'sales' ? d.invoice_number : d.purchase_number).toLowerCase();
                      const party = String(tab === 'sales' ? d.customer_name : d.supplier_name).toLowerCase();
                      const dt = String(tab === 'sales' ? d.invoice_date : d.purchase_date).toLowerCase();
                      return num.includes(q) || party.includes(q) || dt.includes(q);
                    })
                  : docs;
                return (
                  <>
                    <div className="relative flex items-center">
                      <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
                      <input
                        type="text"
                        value={
                          docDropdownOpen
                            ? docSearch
                            : selectedDoc
                            ? docLabel(selectedDoc)
                            : ''
                        }
                        onFocus={() => {
                          setDocSearch('');
                          setDocDropdownOpen(true);
                        }}
                        onChange={(e) => {
                          setDocSearch(e.target.value);
                          setDocDropdownOpen(true);
                        }}
                        placeholder={
                          tab === 'sales'
                            ? 'Search invoice # or customer name...'
                            : 'Search purchase # or supplier name...'
                        }
                        className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-8 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
                      />
                      {(selectedDocId || docSearch) && (
                        <button
                          type="button"
                          aria-label="Clear selection"
                          onClick={() => {
                            setSelectedDocId('');
                            setDocSearch('');
                            setReturnItems([]);
                            setDocDropdownOpen(true);
                          }}
                          className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
                        >
                          <X className="h-3.5 w-3.5" />
                        </button>
                      )}
                    </div>
                    {docDropdownOpen && (
                      <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
                        {filteredDocs.length === 0 ? (
                          <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
                            No matching {tab === 'sales' ? 'invoice' : 'purchase'} found.
                          </div>
                        ) : (
                          filteredDocs.map((d) => (
                            <button
                              key={d.id}
                              type="button"
                              onClick={() => {
                                const idStr = String(d.id);
                                setSelectedDocId(idStr);
                                setDocSearch(docLabel(d));
                                setDocDropdownOpen(false);
                                loadSelectedDocItems(idStr);
                              }}
                              className={`flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-[var(--bg-hover)] ${
                                String(selectedDocId) === String(d.id)
                                  ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                                  : 'text-[var(--text-primary)]'
                              }`}
                            >
                              <span className="truncate font-medium">{docLabel(d)}</span>
                              <span className="ml-2 shrink-0 text-[11px] text-[var(--text-muted)]">
                                {formatCurrency(d.total_amount)}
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
            <Input
              label="Return Date"
              type="date"
              required
              max={getTodayDateStr()}
              value={returnDate}
              onChange={(e) => setReturnDate(e.target.value)}
            />
          </div>
          <Input
            label="Reason"
            value={reason}
            onChange={(e) => setReason(e.target.value)}
            placeholder="Reason for return"
          />

          <div className="max-h-60 space-y-2 overflow-y-auto rounded-lg border border-[var(--border-color)] p-3">
            {returnItems.map((it, idx) => (
              <div key={it.item_id} className="grid items-center gap-3 sm:grid-cols-12">
                <div className="sm:col-span-5 text-xs">
                  <p className="font-medium text-[var(--text-primary)]">{it.product_name}</p>
                  <p className="text-[var(--text-muted)]">
                    {formatVariantLabel(it.size_snapshot, it.colour_snapshot)
                      ? `${formatVariantLabel(it.size_snapshot, it.colour_snapshot)} · `
                      : ''}
                    Orig: {formatQuantity(it.max_qty)} {it.unit_short_name}
                  </p>
                </div>
                <div className="sm:col-span-3">
                  <Input
                    type="number"
                    min="0"
                    step="1"
                    value={it.return_qty}
                    onChange={(e) => {
                      const val = e.target.value;
                      setReturnItems((prev) =>
                        prev.map((row, i) => (i === idx ? { ...row, return_qty: val } : row))
                      );
                    }}
                  />
                </div>
                {tab === 'sales' && (
                  <div className="sm:col-span-4">
                    <Checkbox
                      label="Restock"
                      checked={it.restock}
                      onChange={(e) => {
                        const checked = e.target.checked;
                        setReturnItems((prev) =>
                          prev.map((row, i) => (i === idx ? { ...row, restock: checked } : row))
                        );
                      }}
                    />
                  </div>
                )}
              </div>
            ))}
          </div>
        </form>
      </Modal>

      <Modal
        open={detailOpen}
        onClose={() => setDetailOpen(false)}
        title={detail ? `Return ${detail.return_number}` : 'Return Details'}
        size="lg"
        footer={
          <Button size="sm" onClick={() => setDetailOpen(false)}>
            Close
          </Button>
        }
      >
        {detail && (
          <div className="space-y-4">
            <Table
              columns={[
                { key: 'product_name', header: 'Item' },
                {
                  key: 'variant',
                  header: 'Size / Colour',
                  render: (r) => formatVariantLabel(r.size_snapshot, r.colour_snapshot) || 'Default',
                },
                { key: 'quantity', header: 'Qty', align: 'right', render: (r) => `${formatQuantity(r.quantity)} ${r.unit_short_name}` },
                ...(tab === 'sales' ? [] : [{ key: 'taxable_amount', header: 'Taxable', align: 'right', render: (r) => formatCurrency(r.taxable_amount) }]),
                { key: 'line_total', header: 'Total', align: 'right', render: (r) => formatCurrency(r.line_total) },
              ]}
              data={detail.items || []}
            />
          </div>
        )}
      </Modal>
    </div>
  );
}
