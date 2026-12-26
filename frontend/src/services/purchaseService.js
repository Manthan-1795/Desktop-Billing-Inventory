import { apiClient } from './api';

export async function fetchPurchases(params = {}) {
  const res = await apiClient.get('/v1/purchases', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function fetchPurchaseDetail(id) {
  const res = await apiClient.get(`/v1/purchases/${id}`);
  return res.data?.data;
}

export async function createPurchase(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/purchases', payload, { headers });
  return res.data;
}

export async function updatePurchaseDraft(id, payload) {
  const res = await apiClient.put(`/v1/purchases/${id}`, payload);
  return res.data;
}

export async function receivePurchase(id, idempotencyKey = null, changes = {}) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.patch(`/v1/purchases/${id}/receive`, changes, { headers });
  return res.data;
}

export async function cancelPurchase(id) {
  const res = await apiClient.patch(`/v1/purchases/${id}/cancel`);
  return res.data;
}
