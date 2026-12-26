import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
  activeVariants, loadPurchaseOptions, purchaseItem, purchasePreview,
  restorePurchaseItems, scanPurchaseVariant, validAmount, purchaseCost, setPurchaseJump,
} from '../src/utils/purchaseEntry.js';

const product = {
  id: 42, cost_price: '300.00', gst_rate: '12.00',
  variants: [
    { id: 8, size: '32', colour: 'Black', current_stock: 0, cost_price: '200.00' },
    { id: 9, size: '34', colour: 'Black', current_stock: 3, cost_price: '400.00' },
    { id: 10, size: '34', colour: 'Blue', current_stock: 0, is_active: '0' },
  ],
};
const [small, large] = activeVariants(product);

test('purchase jumps use two-size steps, preserve smaller costs and support a colour override', () => {
  const variants = [small, large, { ...large, id: 11, size: '38' }, { ...large, id: 12, size: '38', colour: 'Pink' }];
  const row = { ...purchaseItem(product), manualCosts: { 12: '499.00' } };
  const jumped = setPurchaseJump(row, variants, { base: '250.10', start: '34', step: '10.15' });
  assert.deepEqual(variants.map(v => purchaseCost(jumped, v.id)), ['200.00', '250.10', '270.40', '499.00']);
  assert.equal(purchaseCost(setPurchaseJump(jumped, variants, null), 9), '400.00');
  assert.equal(purchaseCost(row, 9), '400.00');
});

test('scanning, totals and draft restore keep final purchase costs', () => {
  const row = setPurchaseJump(purchaseItem(product), [small, large], { base: '200', start: '32', step: '10' });
  const items = scanPurchaseVariant(scanPurchaseVariant([row], product, large), product, large);
  const preview = purchasePreview({ items });
  assert.equal(preview.grandTotal, 470.4);
  assert.equal(preview.lines[0].unit_cost, '210.00');
  assert.deepEqual(purchasePreview({ items: restorePurchaseItems(preview.lines, [product]) }).lines, preview.lines);
  for (const step of ['', '-2', '0', '1.001', '99999999.99']) {
    const invalid = setPurchaseJump(items[0], [small, large], { base: '200', start: '32', step });
    assert.ok(purchasePreview({ items: [invalid] }).error);
  }
});

test('a scan into an empty row adds one piece, including at zero stock', () => {
  assert.equal(activeVariants(product).length, 2);
  const first = scanPurchaseVariant([purchaseItem()], product, small);
  const second = scanPurchaseVariant(first, product, small);
  const third = scanPurchaseVariant(second, product, large);
  assert.equal(first[0].variant_qtys[8], '1');
  assert.equal(third.length, 1);
  const preview = purchasePreview({ items: third });
  assert.deepEqual(preview.lines.map((l) => [l.variant_id, l.quantity, l.unit_cost]), [[8, 2, '200.00'], [9, 1, '400.00']]);
  assert.equal(preview.totalQuantity, 3);
  assert.equal(preview.grandTotal, 896);
});

test('a draft keeps negotiated costs when the catalogue changes and preserves repeated lines', () => {
  const lines = ['149.00', '349.00', '450.00'].map((unit_cost, i) => ({
    product_id: 42, variant_id: i ? 9 : 8, quantity: 1, unit_cost, discount_percent: '2.00', gst_rate: '5.00',
  }));
  const items = restorePurchaseItems(lines, [product]);
  assert.equal(items.length, 2);
  assert.deepEqual(purchasePreview({ items }).lines, lines);
  assert.throws(() => restorePurchaseItems(lines, []), /check the product/i);
  assert.throws(() => restorePurchaseItems([{ ...lines[0], variant_id: 10 }], [product]));
});

test('draft with only a default variant uses the saved common price', () => {
  const simple = { ...product, variants: [{ id: 101, size: 'Default', colour: 'Default' }] };
  const [row] = restorePurchaseItems([{
    product_id: 42, quantity: '2', unit_cost: '37.50', discount_percent: '0', gst_rate: '0',
  }], [simple]);
  assert.equal(row.unit_cost, '37.50');
  assert.equal(purchasePreview({ items: [row] }).grandTotal, 75);
});

test('inclusive tax, exempt products, discounts and per-line rounding match purchase totals', () => {
  const item = { ...purchaseItem(product), variant_qtys: { 8: '1' }, variant_costs: { 8: '112' } };
  const inclusive = purchasePreview({ items: [item], is_tax_inclusive: true });
  assert.equal(inclusive.taxableTotal, 100);
  assert.equal(inclusive.taxTotal, 12);
  assert.equal(inclusive.grandTotal, 112);
  const exempt = { ...item, tax_type: 'exempt', discount_percent: '10' };
  assert.equal(purchasePreview({ items: [exempt] }).grandTotal, 100.8);
  const penny = { ...item, variant_costs: { 8: '0.05' }, discount_percent: '10' };
  assert.equal(purchasePreview({ items: [penny, penny] }).grandTotal, 0.08);
});

test('invalid or incomplete lines cannot be silently skipped', () => {
  for (const qty of ['', '0', '1.25', '-1', '1000001', 'NaN']) {
    const item = { ...purchaseItem(product), variant_qtys: { 8: qty } };
    assert.ok(purchasePreview({ items: [item] }).error);
  }
  assert.ok(purchasePreview({ items: [purchaseItem()] }).error);
  assert.ok(validAmount('0.00'));
  for (const value of ['-1', '1.001', '', '100000000.00']) assert.equal(validAmount(value), false);
});

test('the purchase selector includes active products and suppliers beyond the first page', async () => {
  const rows = await loadPurchaseOptions(async ({ page, is_active }) => {
    assert.equal(is_active, '1');
    return { items: [page], pagination: { total_pages: 3 } };
  });
  assert.deepEqual(rows, [1, 2, 3]);
});
