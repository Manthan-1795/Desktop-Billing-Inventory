import { formatCurrency, formatDate } from './formatters.js';

// WhatsApp links require international digits, without separators or a leading plus.
export function whatsappNumber(value, countryCode = '91') {
  const raw = String(value ?? '').trim().replace(/[\s().-]/g, '');
  if (!/^(?:\+|00)?\d+$/.test(raw) || !/^[1-9]\d{0,2}$/.test(countryCode)) return '';
  const explicit = /^\+|^00/.test(raw);
  let digits = raw.replace(/^\+|^00/, '');
  if (!explicit) {
    digits = digits.replace(/^0/, '');
    if (!(digits.startsWith(countryCode) && digits.length > 10)) digits = countryCode + digits;
  }
  if (!/^[1-9]\d{7,14}$/.test(digits)) return '';
  if (digits.startsWith('91') && !/^91[6-9]\d{9}$/.test(digits)) return '';
  return digits;
}

export function invoiceMessage({ invoice, business, options }) {
  const values = {
    customer: invoice.customer_name_snapshot || 'Customer',
    business,
    invoice: invoice.invoice_number,
    date: formatDate(invoice.invoice_date),
    total: formatCurrency(invoice.total_amount),
    paid: formatCurrency(invoice.paid_amount),
    balance: formatCurrency(invoice.balance_amount),
  };
  return options.template.replace(/\{(\w+)\}/g, (placeholder, key) =>
    Object.hasOwn(values, key) ? values[key] : placeholder
  );
}

export function chatUrl(phone, message) {
  if (!/^[1-9]\d{7,14}$/.test(phone)) throw new Error('Invalid WhatsApp number.');
  return 'https://web.whatsapp.com/send?phone=' + phone + '&text=' + encodeURIComponent(message);
}

// Keep the handle across billing page changes. Reserve a new tab only during a click.
let chatTab;
export function reserveChatTab() {
  const reused = chatTab && !chatTab.closed;
  if (!reused) {
    chatTab = window.open('', 'BillStackWhatsApp');
    if (!chatTab) return null;
    chatTab.opener = null;
  }
  const tab = chatTab;
  return {
    open(phone, message) {
      if (tab.closed) throw new Error('WhatsApp tab was closed.');
      tab.location.replace(chatUrl(phone, message));
      tab.focus();
    },
    cancel() {
      // Never close a previously opened chat if the next request fails.
      if (!reused && !tab.closed) tab.close();
    },
  };
}
