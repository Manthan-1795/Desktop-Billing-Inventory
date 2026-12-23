import { useEffect, useMemo, useRef, useState } from 'react';
import JsBarcode from 'jsbarcode';
import { Printer } from 'lucide-react';
import { Button, Checkbox, Modal, Select } from './ui';
import { A4BarcodeSheetBuilder } from './A4BarcodeSheetBuilder';
import { resolveBarcodeFooterText, useSettingsStore } from '../stores/settingsStore';
import { getColourHex } from '../utils/clothingVariants';
import { formatCurrency, formatQuantity } from '../utils/formatters';

const LABEL_SIZES = [
  { value: '50x38', label: '50 × 38 mm (Default Clothing Tag)', widthMm: 50, heightMm: 38 },
  { value: '50x25', label: '50 × 25 mm (Compact Thermal)', widthMm: 50, heightMm: 25 },
  { value: '60x40', label: '60 × 40 mm (Medium Tag)', widthMm: 60, heightMm: 40 },
  { value: '75x50', label: '75 × 50 mm (Large Hang Tag)', widthMm: 75, heightMm: 50 },
];

function Code128Svg({ value, width = 1.4, height = 38 }) {
  const svgRef = useRef(null);

  useEffect(() => {
    if (!svgRef.current || !value) return;
    try {
      JsBarcode(svgRef.current, String(value), {
        format: 'CODE128',
        displayValue: false,
        margin: 8,
        width,
        height,
        background: '#ffffff',
        lineColor: '#000000',
      });
    } catch {
      // Ignore invalid barcode render
    }
  }, [value, width, height]);

  return <svg ref={svgRef} className="mx-auto block max-w-full" />;
}

function formatInrCompact(val) {
  if (val === null || val === undefined || val === '') return '—';
  const num = Number(val);
  if (!Number.isFinite(num)) return '—';
  return formatCurrency(num);
}

export function BarcodeLabelModal({ open, onClose, product, defaultMode = 'a4' }) {
  const [printMode, setPrintMode] = useState(defaultMode);
  const [selectedIds, setSelectedIds] = useState({});
  const [labelQtyMap, setLabelQtyMap] = useState({});
  const [sizePreset, setSizePreset] = useState('50x38');

  useEffect(() => {
    if (open) {
      setPrintMode(product ? defaultMode : 'a4');
    }
  }, [open, product, defaultMode]);

  const sortedVariants = useMemo(() => {
    const vars = product?.variants || [];
    return [...vars].sort((a, b) => {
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
    });
  }, [product]);

  useEffect(() => {
    if (!open || !product) return;
    const initSel = {};
    const initQty = {};
    for (const v of sortedVariants) {
      const vid = v.id || v.variant_id;
      initSel[vid] = true;
      initQty[vid] = '1';
    }
    setSelectedIds(initSel);
    setLabelQtyMap(initQty);
  }, [open, product, sortedVariants]);

  const selectedVariants = useMemo(
    () =>
      sortedVariants.filter((v) => {
        const vid = v.id || v.variant_id;
        return Boolean(selectedIds[vid]) && Number(labelQtyMap[vid] || 0) > 0 && Boolean(v.barcode);
      }),
    [sortedVariants, selectedIds, labelQtyMap]
  );

  const totalLabelsCount = useMemo(
    () =>
      selectedVariants.reduce(
        (sum, v) => sum + Math.max(0, Math.floor(Number(labelQtyMap[v.id || v.variant_id] || 0))),
        0
      ),
    [selectedVariants, labelQtyMap]
  );

  const allSelected =
    sortedVariants.length > 0 &&
    sortedVariants.every((v) => Boolean(selectedIds[v.id || v.variant_id]));

  const toggleSelectAll = (checked) => {
    const next = {};
    for (const v of sortedVariants) {
      next[v.id || v.variant_id] = checked;
    }
    setSelectedIds(next);
  };

  const preset = LABEL_SIZES.find((s) => s.value === sizePreset) || LABEL_SIZES[0];

  const handlePrint = () => {
    if (!product || totalLabelsCount <= 0) return;

    const labelsHtml = [];
    for (const v of selectedVariants) {
      const vid = v.id || v.variant_id;
      const count = Math.max(0, Math.floor(Number(labelQtyMap[vid] || 0)));
      const mrpVal = v.mrp ?? product.mrp;
      const saleVal = v.selling_price ?? product.selling_price;
      const mrpText = mrpVal !== null && mrpVal !== undefined && mrpVal !== '' ? formatCurrency(mrpVal) : '—';
      const saleText = formatCurrency(saleVal ?? 0);

      // Generate Code 128 SVG string off-DOM for crisp vector printing
      const tempSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      JsBarcode(tempSvg, String(v.barcode), {
        format: 'CODE128',
        displayValue: false,
        margin: 8,
        width: 1.5,
        height: 40,
        background: '#ffffff',
        lineColor: '#000000',
      });
      tempSvg.setAttribute('style', 'display:block;margin:0 auto;max-width:100%;height:auto;');
      const svgMarkup = tempSvg.outerHTML;

      const esc = (str) =>
        String(str ?? '')
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;');

      const footerText = resolveBarcodeFooterText(useSettingsStore.getState().businessProfile);
      const footerHtml = footerText
        ? `<div class="sep"></div><div class="shop">${esc(footerText)}</div>`
        : '';

      const singleLabel = `
        <div class="label">
          <div class="prod-name">${esc(product.name)}</div>
          <div class="row">
            <span>MRP: ${esc(mrpText)}</span>
            <span>SALE: <strong>${esc(saleText)}</strong></span>
          </div>
          <div class="row">
            <span>SIZE: <strong>${esc(v.size)}</strong></span>
            <span>COLOUR: <strong>${esc(v.colour)}</strong></span>
          </div>
          <div class="bc-wrap">${svgMarkup}</div>
          <div class="bc-id">${esc(v.barcode)}</div>
          ${footerHtml}
        </div>
      `;

      for (let i = 0; i < count; i++) {
        labelsHtml.push(singleLabel);
      }
    }

    const html = `<!doctype html>
<html>
<head>
<meta charset="utf-8" />
<title>Print Barcode Labels - ${product.name}</title>
<style>
  @page {
    size: ${preset.widthMm}mm ${preset.heightMm}mm;
    margin: 0;
  }
  * { box-sizing: border-box; }
  html, body {
    margin: 0;
    padding: 0;
    background: #ffffff;
    color: #000000;
    font-family: "Segoe UI", Arial, sans-serif;
  }
  .label {
    width: ${preset.widthMm}mm;
    height: ${preset.heightMm}mm;
    padding: 2mm 2.5mm;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    page-break-after: always;
    break-after: page;
    overflow: hidden;
  }
  .label:last-child {
    page-break-after: auto;
    break-after: auto;
  }
  .prod-name {
    text-align: center;
    font-weight: 700;
    font-size: 9pt;
    line-height: 1.15;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 7pt;
    line-height: 1.2;
  }
  .bc-wrap {
    text-align: center;
    margin: 0.5mm 0;
  }
  .bc-id {
    text-align: center;
    font-size: 7pt;
    font-family: monospace;
    letter-spacing: 0.5px;
    line-height: 1;
  }
  .sep {
    border-top: 0.3mm solid #000000;
    margin: 0.8mm 0 0.5mm;
  }
  .shop {
    text-align: center;
    font-weight: 700;
    font-size: 7.5pt;
    letter-spacing: 0.4px;
    line-height: 1.1;
  }
</style>
</head>
<body>${labelsHtml.join('')}</body>
</html>`;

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
      }, 150);
    } else {
      iframe.remove();
    }
  };

  const previewVariant = selectedVariants[0] || sortedVariants[0] || null;
  const previewMrp = previewVariant ? (previewVariant.mrp ?? product?.mrp) : product?.mrp;
  const previewSale = previewVariant
    ? (previewVariant.selling_price ?? product?.selling_price)
    : product?.selling_price;

  return (
    <Modal
      open={open}
      onClose={onClose}
      title={
        printMode === 'a4'
          ? 'A4 Barcode Sheet (24 Labels / Page)'
          : product
          ? `Print Barcode Labels — ${product.name}`
          : 'Print Barcode Labels'
      }
      description={
        printMode === 'a4'
          ? 'Select variants from any products, set label quantities, and print 3 × 8 A4 sheets (24 labels per page). Printing does not modify stock.'
          : 'Select variants and label copies to print Code 128 clothing tags. Printing does not modify stock.'
      }
      size="xl"
      footer={
        printMode === 'a4' ? null : (
          <div className="flex w-full flex-wrap items-center justify-between gap-2">
            <span className="text-xs text-[var(--text-muted)]">
              Selected: <strong>{selectedVariants.length}</strong> variants · Total Labels:{' '}
              <strong>{totalLabelsCount}</strong>
            </span>
            <div className="flex items-center gap-2">
              <Button type="button" variant="outline" size="sm" onClick={onClose}>
                Close
              </Button>
              <Button
                type="button"
                size="sm"
                disabled={totalLabelsCount <= 0}
                onClick={handlePrint}
              >
                <Printer className="h-3.5 w-3.5" />
                Print {totalLabelsCount} {totalLabelsCount === 1 ? 'Label' : 'Labels'}
              </Button>
            </div>
          </div>
        )
      }
    >
      <div className="mb-4 flex flex-wrap items-center gap-2 border-b border-[var(--border-color)] pb-3">
        <button
          type="button"
          onClick={() => setPrintMode('a4')}
          className={`rounded-lg px-3 py-1.5 text-xs font-semibold transition-colors ${
            printMode === 'a4'
              ? 'bg-[var(--accent)] text-white'
              : 'bg-[var(--bg-subtle)] text-[var(--text-secondary)] hover:bg-[var(--bg-hover)]'
          }`}
        >
          A4 Sheet (3 × 8 · 24 Labels/Page)
        </button>
        {product && (
          <button
            type="button"
            onClick={() => setPrintMode('single')}
            className={`rounded-lg px-3 py-1.5 text-xs font-semibold transition-colors ${
              printMode === 'single'
                ? 'bg-[var(--accent)] text-white'
                : 'bg-[var(--bg-subtle)] text-[var(--text-secondary)] hover:bg-[var(--bg-hover)]'
            }`}
          >
            Single Label Roll (Thermal / Tag)
          </button>
        )}
      </div>

      {printMode === 'a4' ? (
        <A4BarcodeSheetBuilder open={open} initialProduct={product} onClose={onClose} />
      ) : (
        product && (
        <div className="grid gap-4 lg:grid-cols-3">
          {/* Left: Variant Selection & Label Counts */}
          <div className="space-y-3 lg:col-span-2">
            <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/40 px-3 py-2">
              <Checkbox
                label={`Select All Variants (${sortedVariants.length})`}
                checked={allSelected}
                onChange={(e) => toggleSelectAll(e.target.checked)}
              />
              <Select
                value={sizePreset}
                onChange={(e) => setSizePreset(e.target.value)}
                options={LABEL_SIZES}
                wrapperClassName="w-64"
              />
            </div>

            <div className="max-h-80 overflow-auto rounded-lg border border-[var(--border-color)]">
              <table className="w-full border-collapse text-xs">
                <thead className="sticky top-0 bg-[var(--bg-subtle)]">
                  <tr>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-center">Print</th>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-left">Size</th>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-left">Colour</th>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-left">Barcode ID</th>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-right">MRP</th>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-right">Sale</th>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-right">Stock</th>
                    <th className="border-b border-[var(--border-color)] px-2.5 py-2 text-right">Labels</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--border-color)]">
                  {sortedVariants.map((v) => {
                    const vid = v.id || v.variant_id;
                    const checked = Boolean(selectedIds[vid]);
                    const mrpVal = v.mrp ?? product.mrp;
                    const saleVal = v.selling_price ?? product.selling_price;
                    return (
                      <tr key={vid} className="hover:bg-[var(--bg-hover)]/40">
                        <td className="px-2.5 py-2 text-center">
                          <input
                            type="checkbox"
                            checked={checked}
                            onChange={(e) =>
                              setSelectedIds((prev) => ({ ...prev, [vid]: e.target.checked }))
                            }
                            className="h-4 w-4 rounded border-[var(--border-strong)] accent-blue-600"
                          />
                        </td>
                        <td className="px-2.5 py-2 font-semibold">{v.size}</td>
                        <td className="px-2.5 py-2">
                          <span className="inline-flex items-center gap-1.5">
                            <span
                              className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                              style={{ backgroundColor: v.colour_hex || getColourHex(v.colour) }}
                            />
                            {v.colour}
                          </span>
                        </td>
                        <td className="px-2.5 py-2 font-mono text-[11px]">{v.barcode || '—'}</td>
                        <td className="px-2.5 py-2 text-right tabular-nums text-[var(--text-muted)]">
                          {formatInrCompact(mrpVal)}
                        </td>
                        <td className="px-2.5 py-2 text-right font-semibold tabular-nums">
                          {formatCurrency(saleVal ?? 0)}
                        </td>
                        <td className="px-2.5 py-2 text-right tabular-nums text-[var(--text-muted)]">
                          {formatQuantity(v.current_stock)} {product.unit_short_name}
                        </td>
                        <td className="px-2.5 py-1.5 text-right">
                          <input
                            type="number"
                            min="0"
                            step="1"
                            disabled={!checked}
                            value={labelQtyMap[vid] ?? '1'}
                            onChange={(e) =>
                              setLabelQtyMap((prev) => ({ ...prev, [vid]: e.target.value }))
                            }
                            className="h-7 w-16 rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-right text-xs tabular-nums disabled:opacity-50"
                          />
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </div>

          {/* Right: Live Label Preview */}
          <div className="space-y-2">
            <p className="text-xs font-semibold text-[var(--text-primary)]">
              Label Preview ({preset.widthMm} × {preset.heightMm} mm)
            </p>
            <div className="flex flex-col items-center justify-center rounded-lg border border-dashed border-[var(--border-strong)] bg-[var(--bg-subtle)]/40 p-4">
              {previewVariant ? (
                <div className="w-full max-w-[230px] rounded border border-slate-300 bg-white p-3 text-slate-900 shadow-sm">
                  <p className="truncate text-center text-xs font-bold uppercase tracking-tight">
                    {product.name}
                  </p>
                  <div className="mt-1.5 flex items-center justify-between text-[10px]">
                    <span>MRP: {formatInrCompact(previewMrp)}</span>
                    <span>
                      SALE: <strong>{formatCurrency(previewSale ?? 0)}</strong>
                    </span>
                  </div>
                  <div className="mt-0.5 flex items-center justify-between text-[10px]">
                    <span>
                      SIZE: <strong>{previewVariant.size}</strong>
                    </span>
                    <span>
                      COLOUR: <strong>{previewVariant.colour}</strong>
                    </span>
                  </div>
                  <div className="my-1.5">
                    {previewVariant.barcode ? (
                      <Code128Svg value={previewVariant.barcode} width={1.3} height={36} />
                    ) : (
                      <p className="py-3 text-center text-[10px] text-slate-400">No barcode</p>
                    )}
                    <p className="mt-0.5 text-center font-mono text-[10px] tracking-wider">
                      {previewVariant.barcode || '—'}
                    </p>
                  </div>
                  {resolveBarcodeFooterText(useSettingsStore.getState().businessProfile) ? (
                    <div className="border-t border-slate-800 pt-1 text-center text-[10px] font-bold tracking-wide">
                      {resolveBarcodeFooterText(useSettingsStore.getState().businessProfile)}
                    </div>
                  ) : null}
                </div>
              ) : (
                <p className="py-8 text-center text-xs text-[var(--text-muted)]">
                  Select a variant to preview its label.
                </p>
              )}
              {(previewMrp === null || previewMrp === undefined || previewMrp === '') && (
                <p className="mt-2 text-center text-[11px] text-amber-600 dark:text-amber-400">
                  MRP is not set on this product/variant (displays &ldquo;—&rdquo;).
                </p>
              )}
            </div>
          </div>
        </div>
        )
      )}
    </Modal>
  );
}
