import { useEffect, useRef, useState } from 'react';
import { Search, X } from 'lucide-react';
import { formatQuantity } from '../../utils/formatters';

export function ProductSearchSelect({
  products = [],
  value,
  onChange,
  label = 'Product',
  placeholder = 'Search product name, SKU, barcode...',
}) {
  const [query, setQuery] = useState('');
  const [open, setOpen] = useState(false);
  const boxRef = useRef(null);

  const selected = products.find((p) => String(p.id) === String(value));

  useEffect(() => {
    const handleOutside = (e) => {
      if (boxRef.current && !boxRef.current.contains(e.target)) {
        setOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const q = query.trim().toLowerCase();
  const filtered = q
    ? products.filter(
        (p) =>
          p.name?.toLowerCase().includes(q) ||
          p.sku?.toLowerCase().includes(q) ||
          p.barcode?.toLowerCase().includes(q)
      )
    : products;

  return (
    <div ref={boxRef} className="relative space-y-1.5">
      {label && (
        <label className="block text-[13px] font-semibold text-[var(--text-primary)]/90">
          {label}
        </label>
      )}
      <div className="relative flex items-center">
        <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
        <input
          type="text"
          value={open ? query : selected ? `${selected.name} (${selected.sku})` : ''}
          onFocus={() => {
            setQuery('');
            setOpen(true);
          }}
          onChange={(e) => {
            setQuery(e.target.value);
            setOpen(true);
          }}
          placeholder={placeholder}
          className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-8 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
        />
        {(value || query) && (
          <button
            type="button"
            aria-label="Clear product"
            onClick={() => {
              onChange('');
              setQuery('');
              setOpen(true);
            }}
            className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
          >
            <X className="h-3.5 w-3.5" />
          </button>
        )}
      </div>
      {open && (
        <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-60 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
          {filtered.map((p) => (
            <button
              key={p.id}
              type="button"
              onClick={() => {
                onChange(String(p.id));
                setQuery(p.name);
                setOpen(false);
              }}
              className={`flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-[13px] hover:bg-[var(--bg-hover)] ${
                String(value) === String(p.id)
                  ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                  : 'text-[var(--text-primary)]'
              }`}
            >
              <span className="truncate font-medium">
                {p.name}{' '}
                <span className="font-normal text-[var(--text-muted)]">({p.sku})</span>
              </span>
              <span className="shrink-0 text-[11px] text-[var(--text-muted)]">
                Stk: {formatQuantity(p.current_stock)}
              </span>
            </button>
          ))}
          {filtered.length === 0 && (
            <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
              No matching product found.
            </div>
          )}
        </div>
      )}
    </div>
  );
}
