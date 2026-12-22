export function formatCurrency(
  value,
  { locale = 'en-IN', currency = 'INR' } = {}
) {
  const num = Number(value ?? 0);
  if (Number.isNaN(num)) return '₹0.00';

  return new Intl.NumberFormat(locale, {
    style: 'currency',
    currency,
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(num);
}

function isValidCalendarParts(year, month, day) {
  const dt = new Date(year, month - 1, day);
  return (
    dt.getFullYear() === year &&
    dt.getMonth() === month - 1 &&
    dt.getDate() === day
  );
}

export function formatDate(dateString) {
  if (!dateString) return '—';
  const raw = String(dateString).trim();

  // Handle YYYY-MM-DD or YYYY-MM-DD HH:MM:SS or ISO timestamps without timezone day-shift
  const isoMatch = raw.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T\s].*)?$/);
  if (isoMatch) {
    const yyyy = Number(isoMatch[1]);
    const mm = Number(isoMatch[2]);
    const dd = Number(isoMatch[3]);
    if (isValidCalendarParts(yyyy, mm, dd)) {
      return `${isoMatch[3]}/${isoMatch[2]}/${isoMatch[1]}`;
    }
    return raw;
  }

  // Already DD/MM/YYYY
  if (/^\d{2}\/\d{2}\/\d{4}$/.test(raw)) {
    return raw;
  }

  const parsed = new Date(raw);
  if (Number.isNaN(parsed.getTime())) return raw;

  const dd = String(parsed.getDate()).padStart(2, '0');
  const mm = String(parsed.getMonth() + 1).padStart(2, '0');
  const yyyy = parsed.getFullYear();
  return `${dd}/${mm}/${yyyy}`;
}

export function formatDateTime(dateTimeString) {
  if (!dateTimeString) return '—';
  const raw = String(dateTimeString).trim();

  const match = raw.match(/^(\d{4})-(\d{2})-(\d{2})[T\s](\d{2}):(\d{2})(?::(\d{2}))?/);
  if (match) {
    const yyyy = Number(match[1]);
    const mm = Number(match[2]);
    const dd = Number(match[3]);
    if (isValidCalendarParts(yyyy, mm, dd)) {
      const timePart = match[6] ? `${match[4]}:${match[5]}:${match[6]}` : `${match[4]}:${match[5]}`;
      return `${match[3]}/${match[2]}/${match[1]}, ${timePart}`;
    }
    return raw;
  }

  return formatDate(raw);
}

export function formatQuantity(value) {
  const num = Number(value ?? 0);
  if (Number.isNaN(num)) return '0';
  return String(Math.round(num));
}
