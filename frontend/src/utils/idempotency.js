import { apiClient, normalizeApiError } from '../services/api';

export function generateIdempotencyKey(prefix = 'op') {
  const safePrefix = String(prefix || 'op').replace(/[^a-zA-Z0-9_-]/g, '');
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return `${safePrefix}_${crypto.randomUUID()}`;
  }
  const rand = Math.random().toString(36).slice(2, 10);
  return `${safePrefix}_${Date.now()}_${rand}`;
}

export async function fetchIdempotencyStatus(key) {
  const res = await apiClient.get(`/v1/idempotency/${encodeURIComponent(key)}`);
  return res.data?.data || { status: 'not_found' };
}

/**
 * Runs an API mutation with automatic idempotency key reuse on retry and
 * timeout/interruption status recovery via GET /v1/idempotency/{key}.
 */
export async function executeIdempotentRequest({
  keyRef,
  prefix = 'op',
  fn,
  alreadyCommittedMessage = 'This operation was already completed.',
}) {
  if (!keyRef.current) {
    keyRef.current = generateIdempotencyKey(prefix);
  }
  const key = keyRef.current;

  try {
    const result = await fn(key);
    keyRef.current = null;
    return { result, replayed: false };
  } catch (err) {
    const normalized = normalizeApiError(err);
    if (normalized.isNetworkError || normalized.status === 0) {
      try {
        const statusData = await fetchIdempotencyStatus(key);
        if (statusData?.status === 'completed' && statusData.response) {
          keyRef.current = null;
          return {
            result: statusData.response,
            replayed: true,
            recoveredMessage: alreadyCommittedMessage,
          };
        }
        if (statusData?.status === 'processing') {
          const processingErr = new Error(
            'This operation is still processing. Please wait before retrying.'
          );
          processingErr.isProcessing = true;
          throw processingErr;
        }
      } catch (lookupErr) {
        if (lookupErr?.isProcessing) {
          throw lookupErr;
        }
        const uncertainErr = new Error(
          'Unable to confirm the operation status. Please check before retrying.'
        );
        throw uncertainErr;
      }
      throw err;
    }

    // Definitive server rejection (e.g. 422 validation / 409 conflict / 400):
    // clear key so fixing the form and resubmitting generates a fresh key.
    if (!err?.isProcessing) {
      keyRef.current = null;
    }
    throw err;
  }
}
