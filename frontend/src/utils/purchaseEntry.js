export async function loadPurchaseOptions(fetchPage) {
  const options = [];
  let page = 1;
  let pages;
  do {
    const result = await fetchPage({ page, per_page: 100, is_active: '1' });
    options.push(...result.items);
    pages = Number(result.pagination?.total_pages ?? 1);
    page += 1;
  } while (page <= pages);
  return options;
}

export function activeVariants(product) {
  return (product?.variants || []).filter((v) => Number(v.is_active ?? 1) === 1);
}

export function purchaseItem(product) {
  const variants = activeVariants(product);
  const base = variants.length === 1 ? variants[0].cost_price ?? product.cost_price : product?.cost_price;
  const costs = {};
  for (const v of variants) {
    if (v.cost_price != null && Number(v.cost_price) !== Number(base)) {
      costs[v.id] = Number(v.cost_price).toFixed(2);
    }
  }
  return {
    product_id: product ? String(product.id) : '',
    unit_cost: product ? Number(base ?? 0).toFixed(2) : '',
    variant_qtys: {},
    variant_costs: costs,
    discount_percent: '0.00',
    gst_rate: String(product?.gst_rate ?? 0),
    tax_type: product?.tax_type || 'taxable',
  };
}

export function restorePurchaseItems(lines, products) {
  const items = [];
  for (const line of lines) {
    const product = products.find((p) => Number(p.id) === Number(line.product_id));
    const variants = activeVariants(product);
    const variant = line.variant_id
      ? variants.find((v) => Number(v.id) === Number(line.variant_id))
      : variants.length === 1 && variants[0].size === 'Default' ? variants[0] : null;
    if (!variant) throw new Error('Check the product and variant for ' + line.product_name + ' before editing this draft.');
    // Keep repeated lines with different terms or repeated variants separate.
    let item = items.find((row) => row.product_id === String(line.product_id)
      && Number(row.discount_percent) === Number(line.discount_percent)
      && Number(row.gst_rate) === Number(line.gst_rate)
      && row.variant_qtys[variant.id] === undefined);
    if (!item) {
      item = purchaseItem(product);
      item.discount_percent = String(line.discount_percent);
      item.gst_rate = String(line.gst_rate);
      items.push(item);
    }
    item.variant_qtys[variant.id] = String(Number(line.quantity));
    if (variants.length === 1) item.unit_cost = String(line.unit_cost);
    else item.variant_costs[variant.id] = String(line.unit_cost);
  }
  return items;
}

export function scanPurchaseVariant(items, product, variant) {
  const matches = (row) => row.product_id === String(product.id);
  let index = items.findIndex((row) => matches(row) && Number(row.variant_qtys[variant.id]) > 0);
  if (index === -1) index = items.findIndex(matches);
  if (index === -1) index = items.findIndex((row) => !row.product_id);
  const next = [...items];
  if (index === -1) index = next.length;
  const row = next[index]?.product_id ? next[index] : purchaseItem(product);
  const qty = Number(row.variant_qtys[variant.id] || 0);
  next[index] = { ...row, variant_qtys: { ...row.variant_qtys, [variant.id]: String(qty + 1) } };
  return next;
}

export function validAmount(value, limit = 99999999.99) {
  return /^(?:\d+(?:\.\d{0,2})?|\.\d{1,2})$/.test(String(value)) && Number(value) <= limit;
}

// Keep the bill's original costs intact so disabling the jump restores them.
export function setPurchaseJump(item, variants, rule) {
  if (!rule) return { ...item, jump: null };
  const { base, start, step } = rule;
  const costs = {};
  let error = '';
  if (!validAmount(base) || !validAmount(step) || Number(step) <= 0) {
    error = 'Enter a valid base cost and a positive jump with up to two decimal places.';
  } else {
    for (const v of variants) {
      const steps = (Number(v.size) - Number(start)) / 2;
      if (steps < 0 || !Number.isInteger(steps)) continue;
      const paise = Math.round(Number(base) * 100) + steps * Math.round(Number(step) * 100);
      if (paise > 9999999999) error = 'The calculated unit cost is too high. Reduce the base or jump.';
      costs[v.id] = (paise / 100).toFixed(2);
    }
  }
  return { ...item, jump: { base, start, step, costs, error } };
}

export function purchaseCost(item, id) {
  return item.manualCosts?.[id] ?? item.jump?.costs[id] ?? item.variant_costs[id] ?? item.unit_cost;
}

// Match GstCalculator's per-line rounding in paise, including inclusive costs.
export function purchasePreview(form) {
  let subtotal = 0;
  let discount = 0;
  let taxable = 0;
  let tax = 0;
  let totalQuantity = 0;
  let error = '';
  const lines = [];
  for (const item of form.items) {
    if (item.jump?.error) {
      error ||= item.jump.error;
      continue;
    }
    if (!item.product_id) {
      error ||= 'Select a product or remove the empty row.';
      continue;
    }
    if (![item.discount_percent, item.gst_rate].every((v) => validAmount(v || 0, 100))) {
      error ||= 'Discount and GST must be between 0 and 100 with up to two decimal places.';
      continue;
    }
    const before = lines.length;
    for (const [id, value] of Object.entries(item.variant_qtys)) {
      const quantity = Number(value);
      if (quantity === 0) continue;
      if (!Number.isInteger(quantity) || quantity < 0 || quantity > 1000000) {
        error ||= 'Quantities must be whole numbers from 0 to 10,00,000.';
        continue;
      }
      const cost = purchaseCost(item, id);
      if (!validAmount(cost)) {
        error ||= 'Enter a non-negative unit cost with up to two decimal places.';
        continue;
      }
      const gross = quantity * Math.round(Number(cost) * 100);
      const reduction = Math.round(gross * Math.round(Number(item.discount_percent) * 100) / 10000);
      const net = gross - reduction;
      const rate = item.tax_type === 'taxable' ? Math.round(Number(item.gst_rate) * 100) : 0;
      const base = form.is_tax_inclusive ? Math.round(net * 10000 / (10000 + rate)) : net;
      const lineTax = form.is_tax_inclusive ? net - base : Math.round(net * rate / 10000);
      totalQuantity += quantity;
      subtotal += gross;
      discount += reduction;
      taxable += base;
      tax += lineTax;
      lines.push({
        product_id: Number(item.product_id),
        variant_id: Number(id),
        quantity,
        unit_cost: Number(cost).toFixed(2),
        discount_percent: Number(item.discount_percent).toFixed(2),
        gst_rate: Number(item.gst_rate).toFixed(2),
      });
    }
    if (lines.length === before) error ||= 'Enter a quantity for each product or remove unused rows.';
  }
  return {
    lines, error, totalQuantity,
    subtotal: subtotal / 100,
    discountTotal: discount / 100,
    taxableTotal: taxable / 100,
    taxTotal: tax / 100,
    grandTotal: (taxable + tax) / 100,
  };
}
