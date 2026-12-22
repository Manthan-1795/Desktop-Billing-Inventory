import { apiClient } from './api';

export async function fetchDashboardSummary(range = '7d') {
  const response = await apiClient.get('/v1/dashboard', {
    params: { range },
  });
  return response.data;
}
