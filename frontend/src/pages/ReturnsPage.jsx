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
  fetchReturnSources,
  createPurchaseReturn,
  createSalesReturn,
  fetchPurchaseReturnDetail,
  fetchPurchaseReturns,
  fetchSalesReturnDetail,
  fetchSalesReturns,
} from '../services/financeService';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDate, formatQuantity } from '../utils/formatters';
import { getTodayDateStr } from '../utils/validators';
import { formatVariantLabel } from '../utils/clothingVariants';

function remaining(row) {
  return Math.max(0, Number(row.quantity) - Number(row.returned_quantity));
}

function credit(row) {
  const returned = Number(row.returned_quantity);
  const amount = (qty) => Math.round(row.credit_paise * qty / Number(row.quantity));
  return amount(returned + Number(row.return_qty)) - amount(returned);
}

function stockAvailable(rows, row, qty) {
  if (row.current_stock == null) return true;
  const other = rows.filter((r) => r !== row && r.variant_id === row.variant_id)
    .reduce((sum, r) => sum + Number(r.return_qty), 0);
  return other + qty <= Number(row.current_stock);
}

function docLabel(row) {
  return [row.document_number, row.party, formatDate(row.document_date)].join(' · ');
}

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
  const scanRef = useRef(null);
  const [queue, setQueue] = useState([]);
  const [choices, setChoices] = useState([]);
  const [lastItem, setLastItem] = useState(null);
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

  const selectedDocId = returnItems[0]?.document_id;
  const selectedDoc = returnItems[0];
  const busy = queue.length > 0 || choices.length > 0;
  const total = returnItems.reduce((sum, row) => sum + credit(row), 0);
  const isSale = tab === 'sales';
  const docName = isSale ? 'invoice' : 'purchase';

  useEffect(() => {
    if (!modalOpen || !docDropdownOpen) return;
    let active = true;
    setDocs(null);
    const timer = setTimeout(() => {
      fetchReturnSources(tab, { search: docSearch.trim() || undefined })
        .then((rows) => { if (active) setDocs(rows); })
        .catch((err) => { if (active) { setDocs([]); setFormError(normalizeApiError(err).message); } });
    }, 160);
    return () => { active = false; clearTimeout(timer); };
  }, [modalOpen, docDropdownOpen, docSearch, tab]);

  const resetEntry = () => {
    setReturnItems([]);
    setDocDropdownOpen(false);
    setDocSearch('');
    setFormError('');
    setChoices([]);
    setQueue([]);
    setLastItem(null);
    returnKeyRef.current = null;
  };

  const openModal = () => {
    resetEntry();
    setReason('');
    setReturnDate(getTodayDateStr());
    setModalOpen(true);
  };

  const scan = () => {
    const input = scanRef.current;
    const barcode = input.value.trim().toUpperCase();
    input.value = '';
    input.focus();
    if (!barcode || saving) return;
    setDocDropdownOpen(false);
    setQueue((prev) => [...prev, { barcode }]);
  };

  // Process one scan at a time, including scans received during the first lookup.
  const request = queue[0];
  useEffect(() => {
    if (!modalOpen || !request || choices.length) return;
    let active = true;
    const process = async () => {
      let rows = returnItems;
      let target = request.line;
      if (request.barcode) {
        const matching = selectedDocId
          ? rows.filter((row) => row.barcode?.toUpperCase() === request.barcode)
          : await fetchReturnSources(tab, { barcode: request.barcode });
        if (!matching.length) throw new Error(selectedDocId
          ? 'This barcode does not belong to the selected ' + docName + '.'
          : 'No eligible ' + docName + ' found for ' + request.barcode + '.');
        const eligible = matching.filter((row) => remaining(row) > Number(row.return_qty || 0));
        if (!eligible.length) throw new Error('All pieces for this barcode are already returned or selected.');
        if (eligible.length > 1) {
          if (active) setChoices(eligible);
          return;
        }
        target = eligible[0];
      }
      if (!selectedDocId) {
        const document_id = target?.document_id ?? request.document_id;
        const lines = await fetchReturnSources(tab, { document_id });
        if (!lines.length) throw new Error('This document is no longer available for returns.');
        rows = lines.map((line) => ({ ...line, return_qty: '', restock: true }));
      }
      if (target) {
        const current = rows.find((row) => row.item_id === target.item_id);
        if (!current || remaining(current) <= Number(current.return_qty)) {
          throw new Error('This item has already been returned or selected.');
        }
        const next = Number(current.return_qty) + 1;
        if (!Number.isInteger(next) || next < 1) throw new Error('Correct the return quantity before scanning.');
        if (!isSale && !stockAvailable(rows, current, next)) throw new Error('Insufficient stock for this purchase return.');
        rows = rows.map((row) => row === current ? { ...row, return_qty: String(next) } : row);
      }
      if (active) {
        setReturnItems(rows);
        setLastItem(target?.item_id ?? null);
        setFormError('');
      }
    };
    process().catch((err) => {
      if (active) setFormError(err.response ? normalizeApiError(err).message : err.message);
    }).finally(() => {
      if (!active) return;
      setQueue((prev) => prev.slice(1));
      scanRef.current?.focus({ preventScroll: true });
    });
    return () => { active = false; };
  }, [modalOpen, request, choices, selectedDocId, returnItems, tab, docName, isSale]);

  const handleSave = async (e) => {
    e.preventDefault();
    if (submitLockRef.current || busy) return;
    if (scanRef.current?.value.trim()) {
      scan();
      return;
    }
    for (const row of returnItems) {
      const qty = Number(row.return_qty);
      if (!Number.isInteger(qty) || qty < 0 || qty > remaining(row)) {
        setFormError('Check the return quantities. Use whole pieces within the remaining amount.');
        return;
      }
      if (!isSale && qty && !stockAvailable(returnItems, row, qty)) {
        setFormError('Insufficient stock for ' + row.product_name + '.');
        return;
      }
    }
    const activeItems = returnItems.filter((it) => Number(it.return_qty || 0) > 0);
    if (!selectedDocId || activeItems.length === 0) {
      setFormError('Select a document and enter a positive return quantity for at least one item.');
      return;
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
        onClose={() => { if (!saving) setModalOpen(false); }}
        title={tab === 'sales' ? 'New Sales Return' : 'New Purchase Return'}
        size="xl"
        footer={
          <>
            <strong className="mr-auto text-sm">Return total {formatCurrency(total / 100)}</strong>
            <Button variant="outline" size="sm" disabled={saving} onClick={() => setModalOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="return-form" size="sm" disabled={busy || !returnItems.some((it) => Number(it.return_qty) > 0)} loading={saving}>
              Record Return
            </Button>
          </>
        }
      >
        <form id="return-form" onSubmit={handleSave} onKeyDown={(e) => {
          if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault();
        }}>
          <fieldset disabled={saving} className="min-w-0 space-y-4">
          {formError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {formError}
            </p>
          )}
          <div className="space-y-2">
            <label htmlFor="return-barcode" className="text-xs font-semibold">Scan product barcode</label>
            <div className="flex gap-2">
              <input ref={scanRef} id="return-barcode" autoFocus autoComplete="off" maxLength={64}
                placeholder="Scan barcode or enter ID + Enter"
                className="h-10 min-w-0 flex-1 rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-3 text-sm text-[var(--text-primary)] focus:border-[var(--accent)] focus:outline-none"
                onFocus={() => setDocDropdownOpen(false)}
                onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); scan(); } }} />
              <Button type="button" variant="outline" onClick={scan}>Add</Button>
            </div>
            {choices.length > 0 ? (
              <div className="rounded-lg border border-[var(--border-color)] p-2">
                <div className="flex items-center justify-between text-xs font-semibold">
                  Choose the original {docName} and price
                  <Button size="sm" variant="ghost" onClick={() => {
                    setChoices([]); setQueue([]); scanRef.current?.focus();
                  }}>Cancel scan</Button>
                </div>
                <div className="max-h-48 overflow-auto">
                  {choices.map((line) => (
                    <button key={line.item_id} type="button"
                      className="flex w-full items-center justify-between gap-2 rounded px-2 py-2 text-left text-xs hover:bg-[var(--bg-hover)]"
                      onClick={() => {
                        setChoices([]);
                        setQueue((prev) => [{ line }, ...prev]);
                      }}>
                      <span>{docLabel(line)}<br />{line.product_name} · {formatVariantLabel(line.size_snapshot, line.colour_snapshot)} · {remaining(line)} remaining</span>
                      <strong>{formatCurrency(line.unit_price)}{Number(line.discount_percent) > 0 && ' (−' + Number(line.discount_percent) + '%)'}</strong>
                    </button>
                  ))}
                </div>
              </div>
            ) : queue.length > 0 ? <p role="status">Checking {docName}…</p> : null}
          </div>
          <div className="grid gap-4 sm:grid-cols-2">
            <div ref={docBoxRef} className="relative space-y-1.5">
              <label htmlFor="return-document" className="block text-xs font-semibold">
                {isSale ? 'Finalized invoice' : 'Received purchase'}
              </label>
              <div className="flex h-9 min-w-0 items-center gap-2 rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-3 focus-within:border-[var(--accent)] focus-within:ring-2 focus-within:ring-[var(--accent)]/30">
                <Search aria-hidden="true" className="h-4 w-4 shrink-0 text-[var(--text-muted)]" />
                <input id="return-document" type="text" autoComplete="off" readOnly={Boolean(selectedDoc)} disabled={busy}
                  className="h-full min-w-0 flex-1 bg-transparent text-sm text-[var(--text-primary)] outline-none"
                  placeholder={'Or search by ' + docName + ' number or name'}
                  value={selectedDoc ? docLabel(selectedDoc) : docSearch}
                  onFocus={() => { if (!selectedDoc) setDocDropdownOpen(true); }}
                  onChange={(e) => { setDocSearch(e.target.value); setDocDropdownOpen(true); }} />
                {(selectedDoc || docSearch) && (
                  <button type="button" aria-label="Clear selection" disabled={busy} className="shrink-0 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
                    onClick={() => {
                      if (returnItems.some((r) => Number(r.return_qty)) && !window.confirm('Clear the selected return quantities?')) return;
                      resetEntry(); scanRef.current?.focus();
                    }}><X className="h-4 w-4" /></button>
                )}
              </div>
              {docDropdownOpen && (
                <div className="absolute inset-x-0 top-full z-30 mt-1 max-h-52 overflow-y-auto rounded-lg border border-[var(--border-color)] bg-[var(--bg-surface)] p-1 shadow-lg">
                  {!docs?.length && <p className="p-2 text-xs">{docs ? 'No matching documents.' : 'Searching…'}</p>}
                  {docs?.map((doc) => (
                    <button key={doc.document_id} type="button"
                      className="block w-full rounded p-2 text-left text-xs hover:bg-[var(--bg-hover)]"
                      onClick={() => { setDocDropdownOpen(false); setQueue([{ document_id: doc.document_id }]); }}>
                      {docLabel(doc)} · {formatCurrency(doc.total_amount)}
                    </button>
                  ))}
                </div>
              )}
            </div>
            <Input
              label="Return Date"
              type="date"
              required
              min={selectedDoc?.document_date}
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

          {selectedDoc && (
            <div className="max-h-72 divide-y divide-[var(--border-color)] overflow-auto rounded-lg border border-[var(--border-color)]">
              {[...returnItems].sort((a, b) => Number(b.item_id === lastItem) - Number(a.item_id === lastItem)).map((it) => {
                const left = remaining(it);
                const update = (changes) => {
                  setFormError('');
                  setReturnItems((rows) => rows.map((r) => r === it ? { ...r, ...changes } : r));
                };
                return (
                  <div key={it.item_id} className={'grid items-center gap-3 p-3 text-xs sm:grid-cols-[1fr_6rem_7rem] ' +
                    (lastItem === it.item_id ? 'bg-blue-50 dark:bg-blue-950/40' : '')}>
                    <div className="space-y-1">
                      <p className="font-semibold text-[var(--text-primary)]">{it.product_name} · {formatVariantLabel(it.size_snapshot, it.colour_snapshot) || 'Default'}</p>
                      <p>Original {isSale ? 'price' : 'cost'} {formatCurrency(it.unit_price)}
                        {Number(it.discount_percent) > 0 && ' · Discount ' + Number(it.discount_percent) + '%'}
                        {Number(it.gst_rate) > 0 && ' · GST ' + Number(it.gst_rate) + '%'}
                      </p>
                      <p>Original {formatQuantity(it.quantity)} · Returned {formatQuantity(it.returned_quantity)} · <strong>{left ? 'Remaining ' + left : 'Fully returned'}</strong>
                        {!isSale && it.current_stock != null && ' · In stock ' + formatQuantity(it.current_stock)}
                      </p>
                    </div>
                    <Input label="Return qty" type="number" min="0" max={left} step="1" placeholder="0"
                      disabled={!left || busy} value={it.return_qty}
                      onChange={(e) => update({ return_qty: e.target.value })} />
                    <div className="space-y-2 text-right">
                      <p className="font-semibold">{formatCurrency(credit(it) / 100)}</p>
                      {isSale && <Checkbox label="Restock" disabled={!left || busy} checked={it.restock}
                        onChange={(e) => update({ restock: e.target.checked })} />}
                    </div>
                  </div>
                );
              })}
            </div>
          )}
          </fieldset>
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
                { key: 'unit_price', header: isSale ? 'Original price' : 'Original cost', align: 'right', render: (r) => formatCurrency(isSale ? r.unit_price : r.unit_cost) },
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
