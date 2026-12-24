import { API_BASE_URL, apiClient } from './api';
import { useAuthStore } from '../stores/authStore';

export async function fetchAuthStatus() {
  const res = await apiClient.get('/v1/auth/status');
  return res.data?.data || { needs_setup: false, authenticated: false, user: null };
}

export async function setupInitialAdmin(payload) {
  const res = await apiClient.post('/v1/auth/setup', payload);
  return res.data?.data;
}

export async function loginUser(payload) {
  const res = await apiClient.post('/v1/auth/login', payload);
  return res.data?.data;
}

export async function logoutUser() {
  const res = await apiClient.post('/v1/auth/logout');
  return res.data;
}

export async function fetchBusinessProfile() {
  const res = await apiClient.get('/v1/settings/business-profile');
  return res.data?.data || {};
}

export async function fetchCompanySettings() {
  const res = await apiClient.get('/v1/settings/company');
  return res.data?.data || {};
}

export async function updateCompanySettings(payload) {
  const res = await apiClient.put('/v1/settings/company', payload);
  return res.data?.data;
}

export async function uploadCompanyLogo(file) {
  const formData = new FormData();
  formData.append('logo', file);
  const res = await apiClient.post('/v1/settings/company/logo', formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return res.data?.data;
}

export function getCompanyLogoUrl() {
  const base = API_BASE_URL.replace(/\/+$/, '');
  return `${base}/v1/settings/company/logo?t=${Date.now()}`;
}

export async function fetchInvoiceSettings() {
  const res = await apiClient.get('/v1/settings/invoice');
  return res.data?.data || {};
}

export async function updateInvoiceSettings(payload) {
  const res = await apiClient.put('/v1/settings/invoice', payload);
  return res.data?.data;
}

export async function fetchApplicationSettings() {
  const res = await apiClient.get('/v1/settings/application');
  return res.data?.data || {};
}

export async function updateApplicationSettings(payload) {
  const res = await apiClient.put('/v1/settings/application', payload);
  return res.data?.data;
}

export async function fetchBackupHistory() {
  const res = await apiClient.get('/v1/backup/history', { timeout: 120000 });
  return res.data?.data?.items || [];
}

export async function createManualBackup() {
  const res = await apiClient.post('/v1/backup', {}, { timeout: 120000 });
  return res.data?.data;
}

export async function restoreFromBackup(id) {
  const res = await apiClient.post(`/v1/backup/${encodeURIComponent(id)}/restore`, {
    confirm: true,
  }, { timeout: 120000 });
  return res.data?.data;
}

export async function inspectUploadedBackup(backupFile, assetsFile = null) {
  const formData = new FormData();
  formData.append('backup_file', backupFile);
  if (assetsFile) {
    formData.append('assets_file', assetsFile);
  }
  const res = await apiClient.post('/v1/backup/inspect', formData, {
    timeout: 120000,
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return res.data?.data;
}

export async function restoreFromUploadedBackup(backupFile, assetsFile = null) {
  const formData = new FormData();
  formData.append('confirm', 'true');
  formData.append('backup_file', backupFile);
  if (assetsFile) {
    formData.append('assets_file', assetsFile);
  }
  const res = await apiClient.post('/v1/backup/restore-upload', formData, {
    timeout: 120000,
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return res.data?.data;
}

export async function downloadPortableBackupBundle(id) {
  const res = await apiClient.get(`/v1/backup/${encodeURIComponent(id)}/bundle`, {
    timeout: 120000,
    responseType: 'blob',
  });
  const url = URL.createObjectURL(res.data);
  const link = document.createElement('a');
  link.href = url;
  link.download = String(id).replace(/\.sql$/i, '') + '.zip';
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}

export async function deleteBackupFile(id) {
  const res = await apiClient.delete(`/v1/backup/${encodeURIComponent(id)}`);
  return res.data;
}

export async function downloadBackupFile(id) {
  const res = await apiClient.get(`/v1/backup/${encodeURIComponent(id)}/download`, {
    responseType: 'blob',
  });
  const url = URL.createObjectURL(res.data);
  const link = document.createElement('a');
  link.href = url;
  link.download = id;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}
