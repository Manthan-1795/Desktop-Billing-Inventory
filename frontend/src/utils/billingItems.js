function toCents(val) {
  const num = Number(val ?? 0);
  return Number.isFinite(num) ? Math.round(num * 100) : 0;
}

export function isSameVariantIdentity(a, b) {
  if (!a || !b) return false;
  const prodA = String(a.product_id || '').trim();
  const prodB = String(b.product_id || '').trim();
  const varA = String(a.variant_id || '').trim();
  const varB = String(b.variant_id || '').trim();
  return prodA !== '' && prodA === prodB && varA !== '' && varA === varB;
}

export function hasCompatiblePricing(a, b) {
  return (
    toCents(a.unit_price) === toCents(b.unit_price) &&
    toCents(a.discount_percent || 0) === toCents(b.discount_percent || 0)
  );
}

/**
 * Merges an incoming item (e.g. from barcode scan) into the existing invoice items
 * when product_id + variant_id and pricing match, preserving original row position.
 */
export function mergeOrAddBillingItem(items, incoming, availableStock) {
  const list = Array.isArray(items) ? items : [];
  const addQty = Math.max(1, Math.trunc(Number(incoming.quantity || 1)));
  const maxStock = Number(availableStock ?? 0);

  const matchIdx = list.findIndex((it) => isSameVariantIdentity(it, incoming));
  if (matchIdx >= 0) {
    const existing = list[matchIdx];
    if (!hasCompatiblePricing(existing, incoming)) {
      if (addQty > maxStock) {
        return { ok: false, error: 'insufficient_stock', available: maxStock, items: list };
      }
      return {
        ok: true,
        merged: false,
        pricingConflict: true,
        items: [...list, { ...incoming, quantity: String(addQty) }],
        rowIndex: list.length,
        quantity: addQty,
      };
    }

    const curQty = Math.max(0, Math.trunc(Number(existing.quantity || 0)));
    const combinedQty = curQty + addQty;
    if (combinedQty > maxStock) {
      return { ok: false, error: 'insufficient_stock', available: maxStock, items: list };
    }
    const next = [...list];
    next[matchIdx] = { ...existing, quantity: String(combinedQty) };
    return {
      ok: true,
      merged: true,
      pricingConflict: false,
      items: next,
      rowIndex: matchIdx,
      quantity: combinedQty,
    };
  }

  if (addQty > maxStock) {
    return { ok: false, error: 'insufficient_stock', available: maxStock, items: list };
  }
  return {
    ok: true,
    merged: false,
    pricingConflict: false,
    items: [...list, { ...incoming, quantity: String(addQty) }],
    rowIndex: list.length,
    quantity: addQty,
  };
}

/**
 * After manually updating row `idx` (product_id or variant_id), merges it into
 * an earlier matching row if one exists with compatible pricing and sufficient stock.
 */
export function mergeRowOnVariantSelection(items, idx, updatedRow, availableStock) {
  const list = Array.isArray(items) ? [...items] : [];
  const otherIdx = list.findIndex((it, i) => i !== idx && isSameVariantIdentity(it, updatedRow));

  if (otherIdx < 0) {
    list[idx] = updatedRow;
    return { ok: true, merged: false, pricingConflict: false, items: list, targetIndex: idx };
  }

  const targetRow = list[otherIdx];
  if (!hasCompatiblePricing(targetRow, updatedRow)) {
    list[idx] = updatedRow;
    return { ok: true, merged: false, pricingConflict: true, items: list, targetIndex: idx };
  }

  const targetQty = Math.max(0, Math.trunc(Number(targetRow.quantity || 0)));
  const addedQty = Math.max(1, Math.trunc(Number(updatedRow.quantity || 1)));
  const combinedQty = targetQty + addedQty;
  const maxStock = Number(availableStock ?? 0);

  if (combinedQty > maxStock) {
    return { ok: false, error: 'insufficient_stock', available: maxStock, items: list };
  }

  list[otherIdx] = { ...targetRow, quantity: String(combinedQty) };
  list.splice(idx, 1);
  return {
    ok: true,
    merged: true,
    pricingConflict: false,
    items: list,
    targetIndex: otherIdx > idx ? otherIdx - 1 : otherIdx,
    quantity: combinedQty,
  };
}
