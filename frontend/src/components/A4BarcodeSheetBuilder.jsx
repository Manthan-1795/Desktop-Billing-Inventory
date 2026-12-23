import { useEffect, useMemo, useRef, useState } from 'react';
import JsBarcode from 'jsbarcode';
import {
  AlertTriangle,
  ChevronLeft,
  ChevronRight,
  Minus,
  Plus,
  Printer,
  RotateCcw,
  Search,
  SlidersHorizontal,
  Trash2,
} from 'lucide-react';
import { Button } from './ui';
import { fetchProducts } from '../services/inventoryService';
import { resolveBarcodeFooterText, useSettingsStore } from '../stores/settingsStore';
import { getColourHex } from '../utils/clothingVariants';
import { formatCurrency, formatQuantity } from '../utils/formatters';
import {
  A4_LABELS_PER_PAGE,
  DEFAULT_A4_CALIBRATION,
  buildA4Pages,
  buildA4PrintHtml,
  computeA4CellDimensions,
  loadA4Calibration,
  saveA4Calibration,
} from '../utils/a4BarcodeSheet';

function PreviewCode128Svg({ value }) {
  const svgRef = useRef(null);

  useEffect(() => {
    if (!svgRef.current || !value) return;
    try {
      JsBarcode(svgRef.current, String(value), {
        format: 'CODE128',
        displayValue: false,
        margin: 4,
        width: 1.1,
        height: 22,
        background: '#ffffff',
        lineColor: '#000000',
      });
    } catch {
      // Ignore invalid barcode render
    }
  }, [value]);

  return <svg ref={svgRef} className="mx-auto block h-3.5 w-auto max-w-full" />;
}

function formatInrCompact(val) {
  if (val === null || val === undefined || val === '') return '—';
  const num = Number(val);
  if (!Number.isFinite(num)) return '—';
  return formatCurrency(num);
}

function flattenProductVariants(product) {
  if (!product) return [];
  const vars = Array.isArray(product.variants) ? product.variants : [];
  return vars
    .filter((v) => Boolean(v?.barcode))
    .sort((a, b) => {
      const colCmp = String(a.colour || '').localeCompare(String(b.colour || ''), undefined, {
        sensitivity: 'base',
      });
      if (colCmp !== 0) return colCmp;
      const na = Number(a.size);
      const nb = Number(b.size);
      if (Number.isFinite(na) && Number.isFinite(nb)) return na - nb;
      return String(a.size || '').localeCompare(String(b.size || ''), undefined, {
        numeric: true,
        sensitivity: 'base',
      });
    })
    .map((v) => ({
      variant_id: v.id || v.variant_id,
      product_id: product.id,
      product_name: product.name || product.product_name || '',
      sku: product.sku || '',
      unit_short_name: product.unit_short_name || 'pcs',
      size: v.size,
      colour: v.colour,
      colour_hex: v.colour_hex || getColourHex(v.colour),
      barcode: v.barcode,
      current_stock: Number(v.current_stock ?? 0),
      mrp: v.mrp ?? product.mrp ?? null,
      selling_price: Number(v.selling_price ?? product.selling_price ?? 0),
    }));
}

export function A4BarcodeSheetBuilder({ open, initialProduct, onClose }) {
  const [catalogProducts, setCatalogProducts] = useState([]);
  const [loadingCatalog, setLoadingCatalog] = useState(false);
  const [searchQuery, setSearchQuery] = useState('');
  const [queue, setQueue] = useState([]);
  const [currentPageIndex, setCurrentPageIndex] = useState(0);
  const [showCalibration, setShowCalibration] = useState(false);
  const [calibration, setCalibration] = useState(() => loadA4Calibration());
  const [printing, setPrinting] = useState(false);
  const [printError, setPrintError] = useState('');

  // Load all active products when modal opens (paginated at max 100 per page)
  useEffect(() => {
    if (!open) return;
    let cancelled = false;
    setLoadingCatalog(true);
    (async () => {
      try {
        const first = await fetchProducts({ page: 1, per_page: 100, is_active: '1' });
        const items = Array.isArray(first?.items) ? [...first.items] : [];
        const totalPages = Number(first?.meta?.total_pages || 1);
        for (let p = 2; p <= totalPages; p++) {
          if (cancelled) return;
          const next = await fetchProducts({ page: p, per_page: 100, is_active: '1' });
          if (Array.isArray(next?.items)) items.push(...next.items);
        }
        if (cancelled) return;
        if (initialProduct && !items.some((p) => String(p.id) === String(initialProduct.id))) {
          items.unshift(initialProduct);
        }
        setCatalogProducts(items);
      } catch {
        if (!cancelled && initialProduct) {
          setCatalogProducts([initialProduct]);
        }
      } finally {
        if (!cancelled) setLoadingCatalog(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [open, initialProduct]);

  // Pre-populate queue if opened from a specific product's Print Barcode button
  useEffect(() => {
    if (!open) return;
    setPrintError('');
    setCurrentPageIndex(0);
    if (initialProduct) {
      const initialItems = flattenProductVariants(initialProduct).map((v) => ({
        ...v,
        quantity: 1,
      }));
      setQueue(initialItems);
    } else {
      setQueue([]);
    }
  }, [open, initialProduct]);

  const allCatalogVariants = useMemo(() => {
    const out = [];
    for (const p of catalogProducts) {
      out.push(...flattenProductVariants(p));
    }
    return out;
  }, [catalogProducts]);

  const filteredVariants = useMemo(() => {
    const q = searchQuery.trim().toLowerCase();
    if (!q) return allCatalogVariants.slice(0, 60);
    const terms = q.split(/\s+/).filter(Boolean);
    return allCatalogVariants
      .filter((v) => {
        const haystack = `${v.product_name} ${v.sku} ${v.size} ${v.colour} ${v.barcode}`.toLowerCase();
        return terms.every((t) => haystack.includes(t));
      })
      .slice(0, 80);
  }, [allCatalogVariants, searchQuery]);

  const queueIdsSet = useMemo(
    () => new Set(queue.map((item) => String(item.variant_id))),
    [queue]
  );

  const addVariantToQueue = (variant, qtyToAdd = 1) => {
    setQueue((prev) => {
      const idx = prev.findIndex((it) => String(it.variant_id) === String(variant.variant_id));
      if (idx >= 0) {
        const next = [...prev];
        const cur = Math.max(0, Math.floor(Number(next[idx].quantity || 0)));
        next[idx] = { ...next[idx], quantity: cur + qtyToAdd };
        return next;
      }
      return [...prev, { ...variant, quantity: qtyToAdd }];
    });
  };

  const updateQueueQuantity = (variantId, rawValue) => {
    if (rawValue === '') {
      setQueue((prev) =>
        prev.map((it) =>
          String(it.variant_id) === String(variantId) ? { ...it, quantity: '' } : it
        )
      );
      return;
    }
    const parsed = Math.floor(Number(rawValue));
    if (!Number.isFinite(parsed) || parsed < 0) return;
    setQueue((prev) =>
      prev.map((it) =>
        String(it.variant_id) === String(variantId) ? { ...it, quantity: parsed } : it
      )
    );
  };

  const stepQueueQuantity = (variantId, delta) => {
    setQueue((prev) =>
      prev.map((it) => {
        if (String(it.variant_id) !== String(variantId)) return it;
        const cur = Math.max(0, Math.floor(Number(it.quantity || 0)));
        const next = Math.max(1, cur + delta);
        return { ...it, quantity: next };
      })
    );
  };

  const removeFromQueue = (variantId) => {
    setQueue((prev) => prev.filter((it) => String(it.variant_id) !== String(variantId)));
  };

  const clearQueue = () => {
    setQueue([]);
    setCurrentPageIndex(0);
  };

  const updateCalibrationField = (field, rawVal) => {
    const num = Number(rawVal);
    const next = {
      ...calibration,
      [field]: Number.isFinite(num) ? Math.max(0, Math.min(25, num)) : 0,
    };
    setCalibration(next);
    saveA4Calibration(next);
  };

  const resetCalibration = () => {
    const next = { ...DEFAULT_A4_CALIBRATION };
    setCalibration(next);
    saveA4Calibration(next);
  };

  const { totalLabels, totalPages, pages } = useMemo(() => buildA4Pages(queue), [queue]);

  useEffect(() => {
    if (totalPages === 0) {
      setCurrentPageIndex(0);
    } else if (currentPageIndex >= totalPages) {
      setCurrentPageIndex(totalPages - 1);
    }
  }, [totalPages, currentPageIndex]);

  const businessProfile = useSettingsStore((s) => s.businessProfile);
  const loadBusinessProfile = useSettingsStore((s) => s.loadBusinessProfile);
  const barcodeFooterText = resolveBarcodeFooterText(businessProfile);

  useEffect(() => {
    loadBusinessProfile();
  }, [loadBusinessProfile]);

  const activePage = pages[currentPageIndex] || null;
  const finalPageBlankCount = pages.length > 0 ? pages[pages.length - 1].blankCount : A4_LABELS_PER_PAGE;
  const dims = useMemo(() => computeA4CellDimensions(calibration), [calibration]);

  const hasInvalidZeroQty = queue.some((it) => Number(it.quantity || 0) <= 0);

  const handlePrintA4 = async () => {
    if (totalLabels <= 0 || printing) return;
    setPrinting(true);
    setPrintError('');
    try {
      const html = buildA4PrintHtml(queue, calibration, {
        footerText: barcodeFooterText,
        showFooter: Boolean(barcodeFooterText),
      });
      if (!html) return;

      if (window.desktopApp?.printHtml) {
        const res = await window.desktopApp.printHtml(html, {
          pageSize: 'A4',
          landscape: false,
          scaleFactor: 100,
          margins: { marginType: 'none' },
        });
        if (res && res.success === false && res.error && !/cancel/i.test(res.error)) {
          setPrintError(res.error);
        }
        return;
      }

      // Browser fallback via hidden print iframe
      const iframe = document.createElement('iframe');
      iframe.style.position = 'fixed';
      iframe.style.right = '0';
      iframe.style.bottom = '0';
      iframe.style.width = '0';
      iframe.style.height = '0';
      iframe.style.border = '0';
      document.body.appendChild(iframe);

      const doc = iframe.contentWindow?.document;
      if (doc) {
        doc.open();
        doc.write(html);
        doc.close();
        setTimeout(() => {
          iframe.contentWindow?.focus();
          iframe.contentWindow?.print();
          setTimeout(() => iframe.remove(), 1500);
        }, 180);
      } else {
        iframe.remove();
      }
    } catch (err) {
      setPrintError(err?.message || 'Failed to start A4 print.');
    } finally {
      setPrinting(false);
    }
  };

  return (
    <div className="space-y-4">
      <div className="grid gap-4 lg:grid-cols-12">
        {/* Left: Variant Search, Print Queue & Calibration */}
        <div className="space-y-3 lg:col-span-7">
          {/* Searchable Multi-Product Variant Selector */}
          <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/30 p-3">
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
              <p className="text-xs font-semibold text-[var(--text-primary)]">
                Add Variants from Any Product
              </p>
              <span className="text-[11px] text-[var(--text-muted)]">
                {loadingCatalog
                  ? 'Loading catalog...'
                  : `${allCatalogVariants.length} barcoded variants available`}
              </span>
            </div>

            <div className="relative mb-2">
              <Search className="pointer-events-none absolute left-2.5 top-2.5 h-3.5 w-3.5 text-[var(--text-muted)]" />
              <input
                type="text"
                value={searchQuery}
                onChange={(e) => setSearchQuery(e.target.value)}
                placeholder="Search product name, SKU, size, colour, or barcode ID..."
                aria-label="Search variants for A4 barcode sheet"
                className="h-8 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-3 text-xs text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none"
              />
            </div>

            <div className="max-h-44 overflow-auto rounded border border-[var(--border-color)] bg-[var(--bg-surface)]">
              {filteredVariants.length === 0 ? (
                <p className="py-5 text-center text-xs text-[var(--text-muted)]">
                  {loadingCatalog ? 'Loading variants...' : 'No matching variants found.'}
                </p>
              ) : (
                <table className="w-full border-collapse text-xs">
                  <thead className="sticky top-0 bg-[var(--bg-subtle)]">
                    <tr>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-left">Product / SKU</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-left">Size · Colour</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-left">Barcode</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-right">MRP / Sale</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-right">Stock</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-right">Add</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[var(--border-color)]">
                    {filteredVariants.map((v) => {
                      const inQueue = queueIdsSet.has(String(v.variant_id));
                      return (
                        <tr key={v.variant_id} className="hover:bg-[var(--bg-hover)]/40">
                          <td className="px-2 py-1.5">
                            <div className="max-w-[160px] truncate font-medium text-[var(--text-primary)]">
                              {v.product_name}
                            </div>
                            <div className="text-[10px] text-[var(--text-muted)]">{v.sku}</div>
                          </td>
                          <td className="px-2 py-1.5 whitespace-nowrap">
                            <span className="font-semibold">{v.size}</span>
                            <span className="mx-1 text-[var(--text-muted)]">·</span>
                            <span className="inline-flex items-center gap-1">
                              <span
                                className="h-2 w-2 rounded-full border border-slate-400/50"
                                style={{ backgroundColor: v.colour_hex }}
                              />
                              {v.colour}
                            </span>
                          </td>
                          <td className="px-2 py-1.5 font-mono text-[11px]">{v.barcode}</td>
                          <td className="px-2 py-1.5 text-right tabular-nums whitespace-nowrap">
                            <span className="text-[10px] text-[var(--text-muted)]">
                              {formatInrCompact(v.mrp)}
                            </span>
                            <span className="mx-1 text-[var(--text-muted)]">/</span>
                            <span className="font-semibold">{formatCurrency(v.selling_price)}</span>
                          </td>
                          <td className="px-2 py-1.5 text-right tabular-nums text-[var(--text-muted)]">
                            {formatQuantity(v.current_stock)} {v.unit_short_name}
                          </td>
                          <td className="px-2 py-1.5 text-right">
                            <Button
                              type="button"
                              size="sm"
                              variant={inQueue ? 'outline' : 'primary'}
                              onClick={() => addVariantToQueue(v, 1)}
                            >
                              <Plus className="h-3 w-3" />
                              {inQueue ? '+1' : 'Add'}
                            </Button>
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              )}
            </div>
          </div>

          {/* Selected Print Queue */}
          <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-surface)] p-3">
            <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
              <div>
                <p className="text-xs font-semibold text-[var(--text-primary)]">
                  Print Queue (Selection Order) — {queue.length}{' '}
                  {queue.length === 1 ? 'variant' : 'variants'}
                </p>
                <p className="text-[11px] text-[var(--text-muted)]">
                  Labels are placed left-to-right, top-to-bottom across 24-slot A4 pages. Stock is never modified.
                </p>
              </div>
              {queue.length > 0 && (
                <Button type="button" variant="outline" size="sm" onClick={clearQueue}>
                  <Trash2 className="h-3.5 w-3.5" />
                  Clear All
                </Button>
              )}
            </div>

            {queue.length === 0 ? (
              <div className="rounded-lg border border-dashed border-[var(--border-strong)] bg-[var(--bg-subtle)]/30 py-6 text-center text-xs text-[var(--text-muted)]">
                No variants selected yet. Search and add variants above to build your A4 barcode sheet.
              </div>
            ) : (
              <div className="max-h-56 overflow-auto rounded border border-[var(--border-color)]">
                <table className="w-full border-collapse text-xs">
                  <thead className="sticky top-0 bg-[var(--bg-subtle)]">
                    <tr>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-left">#</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-left">Product · Variant</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-left">Barcode</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-right">Sale</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-right">Labels Qty</th>
                      <th className="border-b border-[var(--border-color)] px-2 py-1.5 text-center">Remove</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[var(--border-color)]">
                    {queue.map((item, idx) => (
                      <tr key={item.variant_id} className="hover:bg-[var(--bg-hover)]/40">
                        <td className="px-2 py-1.5 text-[11px] text-[var(--text-muted)]">{idx + 1}</td>
                        <td className="px-2 py-1.5">
                          <div className="max-w-[170px] truncate font-medium text-[var(--text-primary)]">
                            {item.product_name}
                          </div>
                          <div className="text-[11px] text-[var(--text-muted)]">
                            Size {item.size} · {item.colour}
                          </div>
                        </td>
                        <td className="px-2 py-1.5 font-mono text-[11px]">{item.barcode}</td>
                        <td className="px-2 py-1.5 text-right font-semibold tabular-nums">
                          {formatCurrency(item.selling_price)}
                        </td>
                        <td className="px-2 py-1.5 text-right">
                          <div className="inline-flex items-center gap-1">
                            <button
                              type="button"
                              aria-label={`Decrease quantity for ${item.product_name} ${item.size} ${item.colour}`}
                              onClick={() => stepQueueQuantity(item.variant_id, -1)}
                              className="flex h-6 w-6 items-center justify-center rounded border border-[var(--border-strong)] bg-[var(--bg-subtle)] text-[var(--text-primary)] hover:bg-[var(--bg-hover)]"
                            >
                              <Minus className="h-3 w-3" />
                            </button>
                            <input
                              type="number"
                              min="1"
                              step="1"
                              aria-label={`Label quantity for ${item.product_name} ${item.size} ${item.colour}`}
                              value={item.quantity}
                              onChange={(e) => updateQueueQuantity(item.variant_id, e.target.value)}
                              className="h-6 w-14 rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-1.5 text-center text-xs tabular-nums"
                            />
                            <button
                              type="button"
                              aria-label={`Increase quantity for ${item.product_name} ${item.size} ${item.colour}`}
                              onClick={() => stepQueueQuantity(item.variant_id, 1)}
                              className="flex h-6 w-6 items-center justify-center rounded border border-[var(--border-strong)] bg-[var(--bg-subtle)] text-[var(--text-primary)] hover:bg-[var(--bg-hover)]"
                            >
                              <Plus className="h-3 w-3" />
                            </button>
                          </div>
                        </td>
                        <td className="px-2 py-1.5 text-center">
                          <button
                            type="button"
                            aria-label={`Remove ${item.product_name} ${item.size} ${item.colour}`}
                            onClick={() => removeFromQueue(item.variant_id)}
                            className="rounded p-1 text-red-600 hover:bg-red-50 dark:text-red-400 dark:hover:bg-red-950/40"
                          >
                            <Trash2 className="h-3.5 w-3.5" />
                          </button>
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}

            {hasInvalidZeroQty && (
              <p className="mt-2 text-[11px] text-amber-600 dark:text-amber-400">
                Variants with 0 or empty label quantity are excluded from the A4 sheet.
              </p>
            )}
          </div>

          {/* Printer Margin & Spacing Calibration */}
          <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/30 px-3 py-2">
            <div className="flex items-center justify-between">
              <button
                type="button"
                onClick={() => setShowCalibration((v) => !v)}
                className="inline-flex items-center gap-1.5 text-xs font-semibold text-[var(--text-primary)] hover:text-[var(--accent-text)]"
              >
                <SlidersHorizontal className="h-3.5 w-3.5" />
                Printer Alignment &amp; Spacing (mm)
              </button>
              <span className="text-[11px] text-[var(--text-muted)]">
                Cell: {dims.cellWidthMm.toFixed(1)} × {dims.cellHeightMm.toFixed(1)} mm
              </span>
            </div>

            {showCalibration && (
              <div className="mt-2.5 grid grid-cols-2 gap-2 sm:grid-cols-5">
                <label className="space-y-1 text-[11px]">
                  <span className="text-[var(--text-muted)]">Top Margin</span>
                  <input
                    type="number"
                    step="0.5"
                    min="0"
                    max="25"
                    value={calibration.topMarginMm}
                    onChange={(e) => updateCalibrationField('topMarginMm', e.target.value)}
                    className="h-7 w-full rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-xs tabular-nums"
                  />
                </label>
                <label className="space-y-1 text-[11px]">
                  <span className="text-[var(--text-muted)]">Left Margin</span>
                  <input
                    type="number"
                    step="0.5"
                    min="0"
                    max="25"
                    value={calibration.leftMarginMm}
                    onChange={(e) => updateCalibrationField('leftMarginMm', e.target.value)}
                    className="h-7 w-full rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-xs tabular-nums"
                  />
                </label>
                <label className="space-y-1 text-[11px]">
                  <span className="text-[var(--text-muted)]">Horizontal Gap</span>
                  <input
                    type="number"
                    step="0.5"
                    min="0"
                    max="12"
                    value={calibration.colGapMm}
                    onChange={(e) => updateCalibrationField('colGapMm', e.target.value)}
                    className="h-7 w-full rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-xs tabular-nums"
                  />
                </label>
                <label className="space-y-1 text-[11px]">
                  <span className="text-[var(--text-muted)]">Vertical Gap</span>
                  <input
                    type="number"
                    step="0.5"
                    min="0"
                    max="12"
                    value={calibration.rowGapMm}
                    onChange={(e) => updateCalibrationField('rowGapMm', e.target.value)}
                    className="h-7 w-full rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-xs tabular-nums"
                  />
                </label>
                <div className="flex items-end">
                  <Button type="button" variant="outline" size="sm" onClick={resetCalibration}>
                    <RotateCcw className="h-3 w-3" />
                    Reset
                  </Button>
                </div>
              </div>
            )}
          </div>
        </div>

        {/* Right: Live A4 3x8 Print Preview */}
        <div className="space-y-2.5 lg:col-span-5">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <p className="text-xs font-semibold text-[var(--text-primary)]">
                A4 Print Preview (210 × 297 mm · 3 × 8)
              </p>
              <p className="text-[11px] text-[var(--text-muted)]">
                Total: <strong>{totalLabels}</strong> labels ·{' '}
                <strong>{totalPages}</strong> {totalPages === 1 ? 'page' : 'pages'}
                {totalPages > 0 && activePage && (
                  <>
                    {' '}
                    · Page {activePage.pageNumber}: <strong>{activePage.labelsCount}</strong> labels,{' '}
                    <strong>{activePage.blankCount}</strong> blank
                  </>
                )}
              </p>
            </div>
            {totalPages > 1 && (
              <div className="inline-flex items-center gap-1">
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  disabled={currentPageIndex === 0}
                  onClick={() => setCurrentPageIndex((p) => Math.max(0, p - 1))}
                  aria-label="Previous preview page"
                >
                  <ChevronLeft className="h-3.5 w-3.5" />
                </Button>
                <span className="px-1.5 text-xs font-medium tabular-nums">
                  {currentPageIndex + 1} / {totalPages}
                </span>
                <Button
                  type="button"
                  size="sm"
                  variant="outline"
                  disabled={currentPageIndex >= totalPages - 1}
                  onClick={() => setCurrentPageIndex((p) => Math.min(totalPages - 1, p + 1))}
                  aria-label="Next preview page"
                >
                  <ChevronRight className="h-3.5 w-3.5" />
                </Button>
              </div>
            )}
          </div>

          {totalLabels > 240 && (
            <div className="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-2 text-[11px] text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/40 dark:text-amber-200">
              <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
              <span>
                Large print job ({totalLabels} labels across {totalPages} A4 pages). Please double-check quantities before printing.
              </span>
            </div>
          )}

          {/* A4 Sheet Visual Canvas */}
          <div className="rounded-lg border border-[var(--border-strong)] bg-[var(--bg-subtle)]/60 p-3">
            {activePage ? (
              <div
                className="mx-auto w-full max-w-[380px] rounded border border-slate-300 bg-white p-2 text-slate-900 shadow-md"
                style={{ aspectRatio: '210 / 297' }}
                data-testid="a4-preview-sheet"
              >
                <div className="grid h-full w-full grid-cols-3 grid-rows-8 gap-1">
                  {activePage.slots.map((slot, idx) =>
                    slot ? (
                      <div
                        key={`${slot.variant_id}-${idx}`}
                        className="flex flex-col justify-between overflow-hidden rounded-[2px] border border-slate-300 bg-white px-1 py-0.5 text-[6px] leading-[1.05] text-slate-900"
                        data-testid="a4-preview-label"
                      >
                        <div
                          className="shrink-0 truncate text-center text-[6.5px] font-bold uppercase leading-[1.1] text-slate-950"
                          title={slot.product_name}
                        >
                          {slot.product_name}
                        </div>
                        <div className="flex shrink-0 items-center justify-between gap-0.5 text-[5.5px] leading-none">
                          <span className="truncate">MRP {formatInrCompact(slot.mrp)}</span>
                          <span className="truncate font-bold">
                            Sale {formatCurrency(slot.selling_price)}
                          </span>
                        </div>
                        <div className="flex shrink-0 items-center justify-between gap-0.5 text-[5.5px] leading-none">
                          <span>{slot.size}</span>
                          <span className="truncate">{slot.colour}</span>
                        </div>
                        <div className="my-[1px] flex shrink-0 items-center justify-center">
                          <PreviewCode128Svg value={slot.barcode} />
                        </div>
                        <div className="shrink-0 text-center font-mono text-[5.5px] leading-none">
                          {slot.barcode}
                        </div>
                        {barcodeFooterText ? (
                          <div className="shrink-0 border-t border-slate-800 pt-[1px] text-center text-[5.5px] font-bold leading-none tracking-tight">
                            {barcodeFooterText}
                          </div>
                        ) : null}
                      </div>
                    ) : (
                      <div
                        key={`blank-${idx}`}
                        className="rounded-[2px] border border-dashed border-slate-200 bg-slate-50/40"
                        data-testid="a4-preview-blank-slot"
                      />
                    )
                  )}
                </div>
              </div>
            ) : (
              <div
                className="mx-auto flex w-full max-w-[380px] flex-col items-center justify-center rounded border border-dashed border-slate-300 bg-white/80 p-6 text-center text-slate-500"
                style={{ aspectRatio: '210 / 297' }}
              >
                <Printer className="mb-2 h-6 w-6 opacity-40" />
                <p className="text-xs font-medium">A4 Sheet Preview (24 labels / page)</p>
                <p className="mt-1 text-[11px]">Add variants on the left to preview the 3 × 8 layout.</p>
              </div>
            )}
          </div>

          <div className="rounded-lg border border-blue-200 bg-blue-50/70 px-2.5 py-1.5 text-[11px] text-blue-900 dark:border-blue-800/50 dark:bg-blue-950/30 dark:text-blue-200">
            Print settings: select <strong>A4</strong> paper, <strong>Portrait</strong>, and{' '}
            <strong>100% (Actual Size)</strong> scaling.
            {totalPages > 0 && finalPageBlankCount > 0 && (
              <span className="ml-1">
                Final page leaves <strong>{finalPageBlankCount}</strong> blank{' '}
                {finalPageBlankCount === 1 ? 'position' : 'positions'}.
              </span>
            )}
          </div>

          {printError && (
            <div className="rounded-lg border border-red-300 bg-red-50 px-2.5 py-1.5 text-xs text-red-700 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300">
              {printError}
            </div>
          )}
        </div>
      </div>

      {/* Footer Actions */}
      <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--border-color)] pt-3">
        <span className="text-xs text-[var(--text-muted)]">
          Selected: <strong>{totalLabels}</strong> {totalLabels === 1 ? 'label' : 'labels'} ·{' '}
          <strong>{totalPages}</strong> A4 {totalPages === 1 ? 'page' : 'pages'}
        </span>
        <div className="flex items-center gap-2">
          <Button type="button" variant="outline" size="sm" onClick={onClose}>
            Close
          </Button>
          <Button
            type="button"
            size="sm"
            disabled={totalLabels <= 0 || printing}
            onClick={handlePrintA4}
          >
            <Printer className="h-3.5 w-3.5" />
            {printing
              ? 'Preparing A4...'
              : `Print A4 Sheet (${totalLabels} ${totalLabels === 1 ? 'Label' : 'Labels'})`}
          </Button>
        </div>
      </div>
    </div>
  );
}
