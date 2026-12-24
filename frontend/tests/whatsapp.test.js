import { test } from 'node:test';
import assert from 'node:assert/strict';
import { whatsappNumber, chatUrl, invoiceMessage, reserveChatTab } from '../src/utils/whatsapp.js';

test('Indian local, international, and pasted numbers resolve to the same recipient', () => {
  for (const text of ['9876543210', '09876543210', '91 98765 43210', '+91 (98765) 43210', '0091-9876543210']) {
    assert.equal(whatsappNumber(text), '919876543210');
  }
  assert.equal(whatsappNumber('+44 7700 900123'), '447700900123');
  assert.equal(whatsappNumber('07700 900123', '44'), '447700900123');
});
test('Blank and malformed numbers cannot build links', () => {
  for (const number of ['', '123', '91abc9898989898', '1234567890', '918888888888?text=x', '+1234567891234567']) {
    assert.equal(whatsappNumber(number), '');
  }
  assert.throws(() => chatUrl('919999999999/../', 'Hi'));
});
test('The message uses saved amounts, dates and single-pass substitutions', () => {
  const text = invoiceMessage({
    invoice: { customer_name_snapshot: 'A & B {date}', invoice_number: 'INV/1', invoice_date: '2026-12-23',
      total_amount: '125.00', paid_amount: '100', balance_amount: '25' },
    business: 'Shop #1', options: { template: '{business}\n{customer} {invoice} {date} {total} {paid} {balance}' },
  });
  assert.equal(text, 'Shop #1\nA & B {date} INV/1 23/12/2026 ₹125.00 ₹100.00 ₹25.00');
  const url = new URL(chatUrl('919876543210', text));
  assert.equal(url.origin, 'https://web.whatsapp.com');
  assert.equal(url.pathname, '/send');
  assert.deepEqual([...url.searchParams.entries()], [['phone', '919876543210'], ['text', text]]);
});

test('repeat shares reuse the chat, and a closed tab can be reopened', (t) => {
  const tabs = [];
  globalThis.window = {
    open(url, name) {
      assert.equal(name, 'BillStackWhatsApp');
      const tab = {
        closed: false, close() { this.closed = true; }, focus() {},
        location: { replace(to) { tab.url = to; } },
      };
      tabs.push(tab);
      return tab;
    },
  };
  t.after(() => { delete globalThis.window; });
  reserveChatTab().open('919876543210', 'Bill 1');
  reserveChatTab().cancel();
  reserveChatTab().open('919876543211', 'Bill 2');
  assert.equal(tabs.length, 1);
  assert.equal(tabs[0].opener, null);
  assert.equal(tabs[0].url, chatUrl('919876543211', 'Bill 2'));
  tabs[0].close();
  reserveChatTab().cancel();
  assert.equal(tabs.length, 2);
  assert.equal(tabs[1].closed, true);
});
