import { API_BASE_URL, apiClient } from './api';

export async function fetchReport(type, params = {}) {
  const res = await apiClient.get(`/v1/reports/${type}`, { params });
  return res.data?.data || {};
}

export function getReportPdfUrl(type, params = {}) {
  const base = API_BASE_URL.replace(/\/+$/, '');
  const qs = new URLSearchParams();
  Object.entries(params).forEach(([k, v]) => {
    if (v !== undefined && v !== null && v !== '') {
      qs.set(k, String(v));
    }
  });
  const query = qs.toString();
  return `${base}/v1/reports/${type}/pdf${query ? `?${query}` : ''}`;
}

export async function downloadReportPdf(type, params = {}) {
  const res = await apiClient.get(`/v1/reports/${type}/pdf`, {
    params,
    responseType: 'blob',
  });
  const blobUrl = URL.createObjectURL(res.data);
  const link = document.createElement('a');
  link.href = blobUrl;
  link.download = `${type}-report.pdf`;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(blobUrl);
}

export function exportRowsToCsv(filename, columns, rows) {
  const escapeCell = (val) => {
    const str = val === null || val === undefined ? '' : String(val);
    if (/[",\r\n]/.test(str)) {
      return `"${str.replace(/"/g, '""')}"`;
    }
    return str;
  };

  const headerLine = columns.map((c) => escapeCell(c.header)).join(',');
  const bodyLines = rows.map((row) =>
    columns.map((c) => escapeCell(row[c.key])).join(',')
  );

  const csvContent = [headerLine, ...bodyLines].join('\r\n');
  const blob = new Blob(['\uFEFF' + csvContent], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  URL.revokeObjectURL(url);
}
