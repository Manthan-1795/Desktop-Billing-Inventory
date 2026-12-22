export function getTodayDateStr() {
  const d = new Date();
  const y = d.getFullYear();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

export function isValidDateStr(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return false;
  }
  const [y, m, d] = value.split('-').map(Number);
  const dt = new Date(y, m - 1, d);
  return (
    dt.getFullYear() === y &&
    dt.getMonth() === m - 1 &&
    dt.getDate() === d
  );
}

export function isNotFutureDate(value) {
  return isValidDateStr(value) && value <= getTodayDateStr();
}

export function formatIsoToDisplayDate(value) {
  if (typeof value !== 'string' || !value) return '';
  const match = value.trim().match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!match) return '';
  const [, yyyy, mm, dd] = match;
  if (!isValidDateStr(`${yyyy}-${mm}-${dd}`)) return '';
  return `${dd}/${mm}/${yyyy}`;
}

export function parseDisplayDateToIso(value) {
  if (typeof value !== 'string') return null;
  const trimmed = value.trim();
  const match = trimmed.match(/^(\d{2})\/(\d{2})\/(\d{4})$/);
  if (!match) return null;
  const [, ddStr, mmStr, yyyyStr] = match;
  const iso = `${yyyyStr}-${mmStr}-${ddStr}`;
  return isValidDateStr(iso) ? iso : null;
}

export function isValidDisplayDate(value) {
  return parseDisplayDateToIso(value) !== null;
}

export const GSTIN_REGEX = /^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z]{1}[1-9A-Z]{1}Z[0-9A-Z]{1}$/;
export const PHONE_REGEX = /^[0-9+\-\s()]{7,25}$/;
