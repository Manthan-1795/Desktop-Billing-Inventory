export const CLOTHING_SIZES = ['32', '34', '36', '38', '40', '42', '44', '46', '48', '50', '52', '54', '56', '58', '60'];

export const CLOTHING_COLOURS = [
  { name: 'Black', hex: '#111827' },
  { name: 'White', hex: '#F8FAFC' },
  { name: 'Red', hex: '#DC2626' },
  { name: 'Blue', hex: '#2563EB' },
  { name: 'Green', hex: '#16A34A' },
  { name: 'Yellow', hex: '#EAB308' },
  { name: 'Pink', hex: '#EC4899' },
  { name: 'Purple', hex: '#9333EA' },
  { name: 'Orange', hex: '#EA580C' },
  { name: 'Brown', hex: '#78350F' },
  { name: 'Grey', hex: '#6B7280' },
  { name: 'Maroon', hex: '#881337' },
];

export function getColourHex(colourName) {
  const found = CLOTHING_COLOURS.find(
    (c) => c.name.toLowerCase() === String(colourName || '').trim().toLowerCase()
  );
  return found?.hex || '#64748b';
}

export function formatVariantLabel(size, colour) {
  const s = String(size || '').trim();
  const c = String(colour || '').trim();
  if ((!s || s === 'Default') && (!c || c === 'Default')) {
    return null;
  }
  return [s ? `Size ${s}` : null, c || null].filter(Boolean).join(' · ');
}
