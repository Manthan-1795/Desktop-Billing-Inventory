import JsBarcode from 'jsbarcode';
import { formatCurrency } from './formatters';

export const A4_WIDTH_MM = 210;
export const A4_HEIGHT_MM = 297;
export const A4_COLS = 3;
export const A4_ROWS = 8;
export const A4_LABELS_PER_PAGE = A4_COLS * A4_ROWS; // 24

const CALIBRATION_STORAGE_KEY = 'dbi_a4_barcode_calibration';

export const DEFAULT_A4_CALIBRATION = {
  topMarginMm: 8,
  leftMarginMm: 7,
  colGapMm: 3,
  rowGapMm: 2,
};

function clampNumber(val, min, max, fallback) {
  const num = Number(val);
  if (!Number.isFinite(num)) return fallback;
  return Math.min(max, Math.max(min, num));
}

export function sanitizeCalibration(raw) {
  const src = raw && typeof raw === 'object' ? raw : {};
  return {
    topMarginMm: clampNumber(src.topMarginMm, 0, 25, DEFAULT_A4_CALIBRATION.topMarginMm),
    leftMarginMm: clampNumber(src.leftMarginMm, 0, 25, DEFAULT_A4_CALIBRATION.leftMarginMm),
    colGapMm: clampNumber(src.colGapMm, 0, 12, DEFAULT_A4_CALIBRATION.colGapMm),
    rowGapMm: clampNumber(src.rowGapMm, 0, 12, DEFAULT_A4_CALIBRATION.rowGapMm),
  };
}

export function loadA4Calibration() {
  try {
    const raw = localStorage.getItem(CALIBRATION_STORAGE_KEY);
    if (!raw) return { ...DEFAULT_A4_CALIBRATION };
    return sanitizeCalibration(JSON.parse(raw));
  } catch {
    return { ...DEFAULT_A4_CALIBRATION };
  }
}

export function saveA4Calibration(calibration) {
  try {
    localStorage.setItem(CALIBRATION_STORAGE_KEY, JSON.stringify(sanitizeCalibration(calibration)));
  } catch {
    // Ignore storage quota errors
  }
}

export function computeA4CellDimensions(calibration) {
  const cal = sanitizeCalibration(calibration);
  // Use symmetric horizontal & vertical outer margins so 3x8 stays centered and never overflows A4
  const rightMarginMm = cal.leftMarginMm;
  const bottomMarginMm = cal.topMarginMm;
  const usableWidthMm = Math.max(90, A4_WIDTH_MM - cal.leftMarginMm - rightMarginMm - cal.colGapMm * (A4_COLS - 1));
  const usableHeightMm = Math.max(120, A4_HEIGHT_MM - cal.topMarginMm - bottomMarginMm - cal.rowGapMm * (A4_ROWS - 1));
  return {
    ...cal,
    rightMarginMm,
    bottomMarginMm,
    cellWidthMm: Number((usableWidthMm / A4_COLS).toFixed(3)),
    cellHeightMm: Number((usableHeightMm / A4_ROWS).toFixed(3)),
  };
}

/**
 * Expands queued variants in exact selection order into 24-slot A4 pages.
 * Unused positions on the final page remain null (blank) and are never duplicated.
 */
export function buildA4Pages(queue) {
  const expanded = [];
  for (const item of queue || []) {
    const qty = Math.floor(Number(item?.quantity || 0));
    if (!item || !item.barcode || !Number.isFinite(qty) || qty <= 0) continue;
    for (let i = 0; i < qty; i++) {
      expanded.push(item);
    }
  }

  const totalLabels = expanded.length;
  const totalPages = totalLabels === 0 ? 0 : Math.ceil(totalLabels / A4_LABELS_PER_PAGE);
  const pages = [];

  for (let p = 0; p < totalPages; p++) {
    const slice = expanded.slice(p * A4_LABELS_PER_PAGE, (p + 1) * A4_LABELS_PER_PAGE);
    const slots = [...slice];
    while (slots.length < A4_LABELS_PER_PAGE) {
      slots.push(null);
    }
    pages.push({
      pageNumber: p + 1,
      labelsCount: slice.length,
      blankCount: A4_LABELS_PER_PAGE - slice.length,
      slots,
    });
  }

  return {
    totalLabels,
    totalPages,
    pages,
  };
}

function escapeHtml(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function generateCode128SvgMarkup(barcodeValue) {
  const tempSvg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  JsBarcode(tempSvg, String(barcodeValue), {
    format: 'CODE128',
    displayValue: false,
    margin: 6,
    width: 1.35,
    height: 30,
    background: '#ffffff',
    lineColor: '#000000',
  });
  tempSvg.setAttribute('style', 'display:block;margin:0 auto;max-width:100%;height:7.5mm;width:auto;');
  return tempSvg.outerHTML;
}

/**
 * Generates a standalone A4 Portrait HTML document with exact 3x8 mm geometry.
 */
export function buildA4PrintHtml(queue, calibration, options = {}) {
  const { totalLabels, totalPages, pages } = buildA4Pages(queue);
  if (totalLabels === 0 || totalPages === 0) return '';

  const showFooter = options.showFooter !== false;
  const rawFooterText = typeof options.footerText === 'string' ? options.footerText.trim() : 'SIMRAN COLLECTION';
  const footerText = showFooter && rawFooterText !== '' ? rawFooterText : '';
  const dims = computeA4CellDimensions(calibration);
  const svgCache = new Map();

  const renderLabelHtml = (item) => {
    if (!item) {
      return '<div class="label-slot label-slot--blank" aria-hidden="true"></div>';
    }
    let svgMarkup = svgCache.get(item.barcode);
    if (!svgMarkup) {
      svgMarkup = generateCode128SvgMarkup(item.barcode);
      svgCache.set(item.barcode, svgMarkup);
    }
    const mrpText =
      item.mrp !== null && item.mrp !== undefined && item.mrp !== ''
        ? formatCurrency(item.mrp)
        : '—';
    const saleText = formatCurrency(item.selling_price ?? 0);
    const footerHtml = footerText
      ? `<div class="sep"></div><div class="shop">${escapeHtml(footerText)}</div>`
      : '';

    return `
      <div class="label-slot">
        <div class="prod-name">${escapeHtml(item.product_name)}</div>
        <div class="row">
          <span>MRP: ${escapeHtml(mrpText)}</span>
          <span>SALE: <strong>${escapeHtml(saleText)}</strong></span>
        </div>
        <div class="row">
          <span>SIZE: <strong>${escapeHtml(item.size)}</strong></span>
          <span>COLOUR: <strong>${escapeHtml(item.colour)}</strong></span>
        </div>
        <div class="bc-wrap">${svgMarkup}</div>
        <div class="bc-id">${escapeHtml(item.barcode)}</div>
        ${footerHtml}
      </div>
    `;
  };

  const sheetsHtml = pages
    .map(
      (page) => `
      <section class="a4-sheet">
        <div class="a4-grid">
          ${page.slots.map(renderLabelHtml).join('')}
        </div>
      </section>
    `
    )
    .join('');

  return `<!doctype html>
<html>
<head>
<meta charset="utf-8" />
<title>A4 Barcode Labels (${totalLabels} labels · ${totalPages} ${totalPages === 1 ? 'page' : 'pages'})</title>
<style>
  @page {
    size: A4 portrait;
    margin: 0;
  }
  * {
    box-sizing: border-box;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
  }
  html, body {
    margin: 0;
    padding: 0;
    background: #ffffff;
    color: #000000;
    font-family: "Segoe UI", Arial, sans-serif;
  }
  .a4-sheet {
    width: 210mm;
    height: 297mm;
    padding: ${dims.topMarginMm}mm ${dims.rightMarginMm}mm ${dims.bottomMarginMm}mm ${dims.leftMarginMm}mm;
    overflow: hidden;
    page-break-after: always;
    break-after: page;
    background: #ffffff;
  }
  .a4-sheet:last-child {
    page-break-after: auto;
    break-after: auto;
  }
  .a4-grid {
    display: grid;
    grid-template-columns: repeat(3, ${dims.cellWidthMm}mm);
    grid-template-rows: repeat(8, ${dims.cellHeightMm}mm);
    column-gap: ${dims.colGapMm}mm;
    row-gap: ${dims.rowGapMm}mm;
    width: 100%;
    height: 100%;
  }
  .label-slot {
    width: ${dims.cellWidthMm}mm;
    height: ${dims.cellHeightMm}mm;
    padding: 1.5mm 2mm;
    border: 0.2mm solid #cbd5e1;
    border-radius: 1mm;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    overflow: hidden;
    background: #ffffff;
  }
  .label-slot--blank {
    border-color: transparent;
    background: transparent;
  }
  .prod-name {
    flex-shrink: 0;
    text-align: center;
    font-weight: 700;
    font-size: 6.8pt;
    line-height: 1.12;
    color: #000000;
    text-transform: uppercase;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    white-space: normal;
    word-break: break-word;
    overflow: hidden;
  }
  .row {
    flex-shrink: 0;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 1.5mm;
    font-size: 6pt;
    line-height: 1.12;
    white-space: nowrap;
  }
  .row span:last-child {
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .bc-wrap {
    flex-shrink: 0;
    text-align: center;
    margin: 0.25mm 0;
    display: flex;
    justify-content: center;
    align-items: center;
  }
  .bc-id {
    flex-shrink: 0;
    text-align: center;
    font-size: 6pt;
    font-family: Consolas, "Courier New", monospace;
    letter-spacing: 0.5px;
    line-height: 1;
  }
  .sep {
    flex-shrink: 0;
    border-top: 0.25mm solid #000000;
    margin: 0.35mm 0 0.25mm;
  }
  .shop {
    flex-shrink: 0;
    text-align: center;
    font-weight: 700;
    font-size: 6.3pt;
    letter-spacing: 0.4px;
    line-height: 1.05;
  }
</style>
</head>
<body>${sheetsHtml}</body>
</html>`;
}
