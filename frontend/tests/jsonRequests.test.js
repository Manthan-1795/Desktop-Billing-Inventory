import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createServer } from 'vite';

test('actions without fields send JSON objects through the application HTTP client', async (t) => {
  const vite = await createServer({
    root: fileURLToPath(new URL('../', import.meta.url)),
    configFile: false,
    appType: 'custom',
    server: { middlewareMode: true, hmr: false, watch: null },
    optimizeDeps: { noDiscovery: true },
  });
  t.after(() => vite.close());
  const { apiClient } = await vite.ssrLoadModule('/src/services/api.js');
  const invoices = await vite.ssrLoadModule('/src/services/invoiceService.js');
  const purchases = await vite.ssrLoadModule('/src/services/purchaseService.js');
  const settings = await vite.ssrLoadModule('/src/services/settingsService.js');

  // Axios calls the adapter after serializing the body. PHP rejects a literal JSON null.
  const requests = [];
  apiClient.defaults.adapter = async ({ method, url, data, headers }) => {
    requests.push([method, url, data, headers.get('X-Idempotency-Key')]);
    return { status: 200, data: { data: {} } };
  };
  await invoices.prepareInvoiceShare(67);
  await invoices.copyInvoicePdf(67);
  await invoices.refreshInvoicePdf(67);
  await invoices.finalizeInvoice(67, 'finalize-once');
  await purchases.receivePurchase(12, 'receive-once');
  await settings.createManualBackup();
  assert.deepEqual(requests, [
    ['post', '/v1/invoices/67/whatsapp/prepare', '{}', undefined],
    ['post', '/v1/invoices/67/whatsapp/copy-pdf', '{}', undefined],
    ['post', '/v1/invoices/67/save-pdf', '{}', undefined],
    ['patch', '/v1/invoices/67/finalize', '{}', 'finalize-once'],
    ['patch', '/v1/purchases/12/receive', '{}', 'receive-once'],
    ['post', '/v1/backup', '{}', undefined],
  ]);
});
