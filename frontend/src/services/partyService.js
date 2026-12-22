import { apiClient } from './api';

export async function fetchCustomers(params = {}) {
  const res = await apiClient.get('/v1/customers', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function fetchCustomerDetail(id) {
  const res = await apiClient.get(`/v1/customers/${id}`);
  return res.data?.data;
}

export async function createCustomer(payload) {
  const res = await apiClient.post('/v1/customers', payload);
  return res.data;
}

export async function updateCustomer(id, payload) {
  const res = await apiClient.put(`/v1/customers/${id}`, payload);
  return res.data;
}

export async function toggleCustomerStatus(id, isActive) {
  const res = await apiClient.patch(`/v1/customers/${id}/status`, {
    is_active: isActive,
  });
  return res.data;
}

export async function fetchSuppliers(params = {}) {
  const res = await apiClient.get('/v1/suppliers', { params });
  return res.data?.data || { items: [], pagination: { page: 1, total_pages: 1, total: 0 } };
}

export async function fetchSupplierDetail(id) {
  const res = await apiClient.get(`/v1/suppliers/${id}`);
  return res.data?.data;
}

export async function createSupplier(payload) {
  const res = await apiClient.post('/v1/suppliers', payload);
  return res.data;
}

export async function updateSupplier(id, payload) {
  const res = await apiClient.put(`/v1/suppliers/${id}`, payload);
  return res.data;
}

export async function toggleSupplierStatus(id, isActive) {
  const res = await apiClient.patch(`/v1/suppliers/${id}/status`, {
    is_active: isActive,
  });
  return res.data;
}
