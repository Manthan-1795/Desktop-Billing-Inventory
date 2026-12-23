import { apiClient } from './api';

export async function fetchCategories(params = {}) {
  const res = await apiClient.get('/v1/categories', { params });
  return res.data?.data?.items || [];
}

export async function createCategory(payload) {
  const res = await apiClient.post('/v1/categories', payload);
  return res.data;
}

export async function updateCategory(id, payload) {
  const res = await apiClient.put(`/v1/categories/${id}`, payload);
  return res.data;
}

export async function deleteCategory(id) {
  const res = await apiClient.delete(`/v1/categories/${id}`);
  return res.data;
}

export async function fetchUnits(params = {}) {
  const res = await apiClient.get('/v1/units', { params });
  return res.data?.data?.items || [];
}

export async function createUnit(payload) {
  const res = await apiClient.post('/v1/units', payload);
  return res.data;
}

export async function updateUnit(id, payload) {
  const res = await apiClient.put(`/v1/units/${id}`, payload);
  return res.data;
}

export async function deleteUnit(id) {
  const res = await apiClient.delete(`/v1/units/${id}`);
  return res.data;
}

export async function fetchProducts(params = {}) {
  const res = await apiClient.get('/v1/products', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function fetchProductDetail(id) {
  const res = await apiClient.get(`/v1/products/${id}`);
  return res.data?.data;
}

export async function createProduct(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/products', payload, { headers });
  return res.data;
}

export async function updateProduct(id, payload) {
  const res = await apiClient.put(`/v1/products/${id}`, payload);
  return res.data;
}

export async function toggleProductStatus(id, isActive) {
  const res = await apiClient.patch(`/v1/products/${id}/status`, {
    is_active: isActive,
  });
  return res.data;
}

export async function deleteProduct(id) {
  const res = await apiClient.delete(`/v1/products/${id}`);
  return res.data;
}

export async function uploadProductImage(id, file) {
  const formData = new FormData();
  formData.append('image', file);
  const res = await apiClient.post(`/v1/products/${id}/image`, formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return res.data;
}

export async function deleteProductImage(id) {
  const res = await apiClient.delete(`/v1/products/${id}/image`);
  return res.data;
}

export async function fetchNextProductSku(prefix = 'CL') {
  const res = await apiClient.get('/v1/products/next-sku', { params: { prefix } });
  return res.data?.data?.sku || '';
}

export async function lookupVariantByBarcode(code) {
  const res = await apiClient.get(`/v1/products/barcode/${encodeURIComponent(code)}`);
  return res.data?.data;
}

export async function duplicateProduct(id, payload) {
  const res = await apiClient.post(`/v1/products/${id}/duplicate`, payload);
  return res.data;
}

export async function fetchProductDocuments(productId) {
  const res = await apiClient.get(`/v1/products/${productId}/documents`);
  return res.data?.data || [];
}

export async function uploadProductDocument(productId, file, category = 'Other', displayName = '') {
  const formData = new FormData();
  formData.append('document', file);
  formData.append('category', category);
  if (displayName) {
    formData.append('display_name', displayName);
  }
  const res = await apiClient.post(`/v1/products/${productId}/documents`, formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return res.data?.data;
}

export async function updateProductDocument(productId, docId, payload) {
  const res = await apiClient.patch(`/v1/products/${productId}/documents/${docId}`, payload);
  return res.data?.data;
}

export async function replaceProductDocument(productId, docId, file) {
  const formData = new FormData();
  formData.append('document', file);
  const res = await apiClient.post(`/v1/products/${productId}/documents/${docId}/replace`, formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return res.data?.data;
}

export async function deleteProductDocument(productId, docId) {
  const res = await apiClient.delete(`/v1/products/${productId}/documents/${docId}`);
  return res.data;
}

export async function fetchProductDocumentBlob(productId, docId, inline = false) {
  const res = await apiClient.get(`/v1/products/${productId}/documents/${docId}/download`, {
    params: inline ? { inline: '1' } : undefined,
    responseType: 'blob',
  });
  return res.data;
}

export async function fetchInventorySummary() {
  const res = await apiClient.get('/v1/inventory/summary');
  return res.data?.data || { metrics: {}, alerts: [] };
}

export async function fetchInventoryVariants(params = {}) {
  const res = await apiClient.get('/v1/inventory/variants', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function updateVariantMinStock(variantId, minStockLevel) {
  const res = await apiClient.patch(`/v1/inventory/variants/${variantId}/min-stock`, {
    min_stock_level: Number(minStockLevel),
  });
  return res.data?.data;
}

export async function fetchStockMovements(params = {}) {
  const res = await apiClient.get('/v1/inventory/movements', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function createStockAdjustment(payload, idempotencyKey = null) {
  const headers = idempotencyKey ? { 'X-Idempotency-Key': idempotencyKey } : undefined;
  const res = await apiClient.post('/v1/inventory/adjustments', payload, { headers });
  return res.data;
}
