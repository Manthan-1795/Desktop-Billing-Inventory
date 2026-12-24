import { API_BASE_URL, apiClient } from './api';
import { useAuthStore } from '../stores/authStore';

export async function fetchInvoices(params = {}) {
  const res = await apiClient.get('/v1/invoices', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function fetchInvoiceDetail(id) {
  const res = await apiClient.get(`/v1/invoices/${id}`);
  return res.data?.data;
}

export async function fetchWhatsAppOptions() {
  return (await apiClient.get('/v1/whatsapp/settings')).data.data;
}

export async function refreshInvoicePdf(id) {
  return (await apiClient.post('/v1/invoices/' + id + '/save-pdf', {}, { timeout: 60000 })).data.data;
}

export async function prepareInvoiceShare(id) {
  return (await apiClient.post('/v1/invoices/' + id + '/whatsapp/prepare', {}, { timeout: 60000 })).data.data;
}

export async function copyInvoicePdf(id) {
  return (await apiClient.post('/v1/invoices/' + id + '/whatsapp/copy-pdf', {}, { timeout: 60000 })).data.data;
}

export async function createInvoice(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/invoices', payload, { headers, timeout: 60000 });
  return res.data;
}

export async function updateInvoiceDraft(id, payload) {
  const res = await apiClient.put(`/v1/invoices/${id}`, payload);
  return res.data;
}

export async function finalizeInvoice(id, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.patch(`/v1/invoices/${id}/finalize`, {}, { headers, timeout: 60000 });
  return res.data;
}

export async function cancelInvoice(id, cancelReason = null) {
  const res = await apiClient.patch(`/v1/invoices/${id}/cancel`, {
    cancel_reason: cancelReason,
  });
  return res.data;
}

export function getInvoicePdfUrl(id, download = false) {
  const base = API_BASE_URL.replace(/\/+$/, '');
  return `${base}/v1/invoices/${id}/pdf${download ? '?download=1' : ''}`;
}

export function getInvoicePrintUrl(id) {
  const base = API_BASE_URL.replace(/\/+$/, '');
  return `${base}/v1/invoices/${id}/print`;
}

export async function downloadInvoicePdf(id, filename = `invoice-${id}.pdf`) {
  const res = await apiClient.get(`/v1/invoices/${id}/pdf?download=1`, {
    responseType: 'blob',
    timeout: 60000,
  });
  const blobUrl = URL.createObjectURL(res.data);
  const link = document.createElement('a');
  link.href = blobUrl;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(blobUrl);
}

export async function printInvoiceDocument(id) {
  const token = useAuthStore.getState().token;
  if (typeof window !== 'undefined' && typeof window.desktopApp?.printInvoice === 'function') {
    return window.desktopApp.printInvoice(id, token);
  }
  window.open(getInvoicePrintUrl(id), '_blank', 'noopener,noreferrer');
  return { success: true };
}
