import { test } from 'node:test';
import assert from 'node:assert/strict';
import { computeBillingPreview } from '../src/utils/billingPreview.js';

test('a 500 rupee sale stays 500 even if a product carries a purchase tax rate', () => {
  const item = { quantity: '1', unit_price: '500.00', gst_rate: '18', tax_type: 'taxable' };
  assert.deepEqual(computeBillingPreview([item], 'none', 0, false), {
    subtotal: 500, discountTotal: 0, roundOff: 0, grandTotal: 500,
  });
});

test('item discounts, bill discounts and round-off work in paise', () => {
  const items = [
    { quantity: '2', unit_price: '99.99', discount_percent: '10.00' },
    { quantity: '1', unit_price: '0.50', discount_percent: '1.00' },
  ];
  assert.deepEqual(computeBillingPreview(items, 'percent', '10.00', false), {
    subtotal: 200.48, discountTotal: 38.06, roundOff: 0, grandTotal: 162.42,
  });
  assert.deepEqual(computeBillingPreview(items, 'flat', '10', true), {
    subtotal: 200.48, discountTotal: 30.01, roundOff: -0.47, grandTotal: 170,
  });
  assert.equal(computeBillingPreview(items, 'flat', '900', false).grandTotal, 0);
});
