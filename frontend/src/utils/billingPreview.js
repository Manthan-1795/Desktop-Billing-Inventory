// Use paise for every discount and for the final rounding, just like the invoice service.
function hundredths(value) {
  return Math.round(Number(value || 0) * 100);
}

function percentOf(amount, rate) {
  return Math.round((amount * Math.min(10000, Math.max(0, hundredths(rate)))) / 10000);
}

export function computeBillingPreview(items, discountType, discountValue, autoRoundOff) {
  let subtotal = 0;
  let itemDiscount = 0;
  for (const row of items) {
    const gross = Math.round(Number(row.quantity || 0) * hundredths(row.unit_price));
    subtotal += gross;
    itemDiscount += percentOf(gross, row.discount_percent);
  }

  const net = subtotal - itemDiscount;
  let discount = 0;
  if (discountType === 'percent') discount = percentOf(net, discountValue);
  if (discountType === 'flat') discount = Math.min(net, Math.max(0, hundredths(discountValue)));
  const due = net - discount;
  const total = autoRoundOff ? Math.round(due / 100) * 100 : due;
  return {
    subtotal: subtotal / 100,
    discountTotal: (itemDiscount + discount) / 100,
    roundOff: (total - due) / 100,
    grandTotal: total / 100,
  };
}
