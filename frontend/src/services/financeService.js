import { apiClient } from './api';

export async function fetchReturnSources(kind, params) {
  const res = await apiClient.get('/v1/return-sources', { params: { kind, ...params } });
  return res.data.data;
}

export async function fetchCustomerPayments(params = {}) {
  const res = await apiClient.get('/v1/payments', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function recordCustomerPayment(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/payments', payload, { headers });
  return res.data;
}

export async function reverseCustomerPayment(id) {
  const res = await apiClient.patch(`/v1/payments/${id}/reverse`);
  return res.data;
}

export async function fetchSupplierPayments(params = {}) {
  const res = await apiClient.get('/v1/supplier-payments', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function recordSupplierPayment(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/supplier-payments', payload, { headers });
  return res.data;
}

export async function reverseSupplierPayment(id) {
  const res = await apiClient.patch(`/v1/supplier-payments/${id}/reverse`);
  return res.data;
}

export async function fetchSalesReturns(params = {}) {
  const res = await apiClient.get('/v1/sales-returns', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function fetchSalesReturnDetail(id) {
  const res = await apiClient.get(`/v1/sales-returns/${id}`);
  return res.data?.data;
}

export async function createSalesReturn(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/sales-returns', payload, { headers });
  return res.data;
}

export async function fetchPurchaseReturns(params = {}) {
  const res = await apiClient.get('/v1/purchase-returns', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function fetchPurchaseReturnDetail(id) {
  const res = await apiClient.get(`/v1/purchase-returns/${id}`);
  return res.data?.data;
}

export async function createPurchaseReturn(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/purchase-returns', payload, { headers });
  return res.data;
}

export async function fetchExpenseCategories() {
  const res = await apiClient.get('/v1/expense-categories');
  return res.data?.data?.items || [];
}

export async function fetchExpenses(params = {}) {
  const res = await apiClient.get('/v1/expenses', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function createExpense(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/expenses', payload, { headers });
  return res.data;
}

export async function updateExpense(id, payload) {
  const res = await apiClient.put(`/v1/expenses/${id}`, payload);
  return res.data;
}
