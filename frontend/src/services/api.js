import axios from 'axios';
import { useAuthStore } from '../stores/authStore';

const API_BASE_URL =
  (typeof window !== 'undefined' && window.desktopApp?.apiBaseUrl) ||
  import.meta.env.VITE_API_BASE_URL ||
  'http://127.0.0.1:8080/api';

const API_V1_BASE_URL = `${API_BASE_URL.replace(/\/+$/, '')}/v1`;

export function normalizeApiError(error) {
  if (error?.response) {
    const { status, data } = error.response;
    const errors = data?.errors || {};
    let message = data?.message || `Request failed with status ${status}.`;
    if (status === 422 && errors && typeof errors === 'object') {
      const firstField = Object.values(errors).find((v) => Array.isArray(v) && v.length > 0);
      if (firstField) {
        message = String(firstField[0]);
      }
    }
    return {
      message,
      status,
      errors,
      isNetworkError: false,
    };
  }

  return {
    message:
      error?.message || 'Unable to connect to the local PHP API server.',
    status: 0,
    errors: {},
    isNetworkError: true,
  };
}

export const apiClient = axios.create({
  baseURL: API_BASE_URL,
  timeout: 5000,
  headers: {
    Accept: 'application/json',
    'Content-Type': 'application/json',
  },
});

apiClient.interceptors.request.use((config) => {
  const token = useAuthStore.getState().token;
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  const localSecret = typeof window !== 'undefined' ? window.desktopApp?.localSecret : null;
  if (localSecret) {
    config.headers['X-DBI-Client'] = localSecret;
  }
  return config;
});

apiClient.interceptors.response.use(
  (response) => response,
  (error) => {
    const status = error?.response?.status;
    const url = String(error?.config?.url || '');
    if (status === 401 && !url.endsWith('/auth/login') && !url.endsWith('/auth/setup')) {
      useAuthStore.getState().clearAuth();
    }
    error.normalized = normalizeApiError(error);
    return Promise.reject(error);
  }
);

export async function fetchApiHealth() {
  const response = await apiClient.get('/health');
  return response.data;
}

export async function fetchDatabaseHealth() {
  const response = await apiClient.get('/health/database');
  return response.data;
}

export { API_BASE_URL, API_V1_BASE_URL };
