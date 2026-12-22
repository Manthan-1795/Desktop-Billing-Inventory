import { useEffect, useRef, useState } from 'react';
import { Search, X } from 'lucide-react';
import { formatQuantity } from '../../utils/formatters';

export function VariantSearchSelect({
  variants = [],
  value,
  onChange,
  showPrice = true,
  disabled = false,
}) {
  const [sizeQuery, setSizeQuery] = useState('');
  const [sizeOpen, setSizeOpen] = useState(false);
  const [colourQuery, setColourQuery] = useState('');
  const [colourOpen, setColourOpen] = useState(false);

  const sizeRef = useRef(null);
  const colourRef = useRef(null);

  const selected =
    variants.find((v) => String(v.id) === String(value)) || variants[0] || null;

  useEffect(() => {
    const handleOutside = (e) => {
      if (sizeRef.current && !sizeRef.current.contains(e.target)) {
        setSizeOpen(false);
      }
      if (colourRef.current && !colourRef.current.contains(e.target)) {
        setColourOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const uniqueSizes = [];
  const seenSizes = new Set();
  for (const v of variants) {
    if (!seenSizes.has(v.size)) {
      seenSizes.add(v.size);
      uniqueSizes.push(v.size);
    }
  }

  const sq = sizeQuery.trim().toLowerCase();
  const filteredSizes = sq
    ? uniqueSizes.filter((sz) => String(sz).toLowerCase().includes(sq))
    : uniqueSizes;

  // Colours available for the currently selected size (or all variants if none selected)
  const variantsForSize = selected
    ? variants.filter((v) => v.size === selected.size)
    : variants;

  const cq = colourQuery.trim().toLowerCase();
  const filteredColourVariants = cq
    ? variantsForSize.filter((v) => String(v.colour).toLowerCase().includes(cq))
    : variantsForSize;

  const handleSelectSize = (sz) => {
    const matchingForSize = variants.filter((v) => v.size === sz);
    const sameColour = selected
      ? matchingForSize.find((v) => v.colour === selected.colour)
      : null;
    const best =
      sameColour ||
      matchingForSize.find((v) => Number(v.current_stock) > 0) ||
      matchingForSize[0];
    if (best) {
      onChange(String(best.id));
    }
    setSizeQuery(sz);
    setSizeOpen(false);
  };

  const handleSelectColourVariant = (v) => {
    onChange(String(v.id));
    setColourQuery(v.colour);
    setColourOpen(false);
  };

  return (
    <div className="grid grid-cols-2 gap-3">
      {/* Size Search */}
      <div ref={sizeRef} className="relative space-y-1.5">
        <label className="block text-[13px] font-semibold text-[var(--text-primary)]/90">
          Size
        </label>
        <div className="relative flex items-center">
          <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
          <input
            type="text"
            disabled={disabled || variants.length === 0}
            value={sizeOpen ? sizeQuery : selected ? selected.size : ''}
            onFocus={() => {
              setSizeQuery('');
              setSizeOpen(true);
            }}
            onChange={(e) => {
              setSizeQuery(e.target.value);
              setSizeOpen(true);
            }}
            placeholder="Search size..."
            className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-7 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30 disabled:cursor-not-allowed disabled:opacity-60"
          />
          {!disabled && sizeOpen && sizeQuery && (
            <button
              type="button"
              aria-label="Clear size search"
              onClick={() => setSizeQuery('')}
              className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
            >
              <X className="h-3.5 w-3.5" />
            </button>
          )}
        </div>
        {sizeOpen && (
          <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
            {filteredSizes.map((sz) => {
              const sizeStock = variants
                .filter((v) => v.size === sz)
                .reduce((acc, v) => acc + Number(v.current_stock || 0), 0);
              return (
                <button
                  key={sz}
                  type="button"
                  onClick={() => handleSelectSize(sz)}
                  className={`flex w-full items-center justify-between px-3 py-2 text-left text-xs hover:bg-[var(--bg-hover)] ${
                    selected?.size === sz
                      ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                      : 'text-[var(--text-primary)]'
                  }`}
                >
                  <span className="font-medium">
                    {sz === 'Default' ? 'Default' : `Size ${sz}`}
                  </span>
                  <span className="shrink-0 text-[11px] text-[var(--text-muted)]">
                    Stk: {formatQuantity(sizeStock)}
                  </span>
                </button>
              );
            })}
            {filteredSizes.length === 0 && (
              <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
                No matching size.
              </div>
            )}
          </div>
        )}
      </div>

      {/* Colour Search */}
      <div ref={colourRef} className="relative space-y-1.5">
        <label className="block text-[13px] font-semibold text-[var(--text-primary)]/90">
          Colour
        </label>
        <div className="relative flex items-center">
          {selected?.colour_hex && !colourOpen ? (
            <span
              className="pointer-events-none absolute left-3 h-3 w-3 rounded-full border border-slate-400/50"
              style={{ backgroundColor: selected.colour_hex }}
            />
          ) : (
            <Search className="pointer-events-none absolute left-3 h-3.5 w-3.5 text-[var(--text-muted)]" />
          )}
          <input
            type="text"
            disabled={disabled || variants.length === 0}
            value={colourOpen ? colourQuery : selected ? selected.colour : ''}
            onFocus={() => {
              setColourQuery('');
              setColourOpen(true);
            }}
            onChange={(e) => {
              setColourQuery(e.target.value);
              setColourOpen(true);
            }}
            placeholder="Search colour..."
            className="h-9 w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] pl-8 pr-7 text-sm text-[var(--text-primary)] placeholder:text-[var(--text-muted)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30 disabled:cursor-not-allowed disabled:opacity-60"
          />
          {!disabled && colourOpen && colourQuery && (
            <button
              type="button"
              aria-label="Clear colour search"
              onClick={() => setColourQuery('')}
              className="absolute right-2 rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)]"
            >
              <X className="h-3.5 w-3.5" />
            </button>
          )}
        </div>
        {colourOpen && (
          <div className="absolute left-0 right-0 top-full z-30 mt-1 max-h-56 overflow-auto rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] py-1 shadow-lg">
            {filteredColourVariants.map((v) => {
              const vPrice =
                showPrice && v.selling_price !== null && v.selling_price !== undefined
                  ? ` · ₹${Number(v.selling_price).toFixed(0)}`
                  : '';
              return (
                <button
                  key={v.id}
                  type="button"
                  onClick={() => handleSelectColourVariant(v)}
                  className={`flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-xs hover:bg-[var(--bg-hover)] ${
                    String(selected?.id) === String(v.id)
                      ? 'bg-[var(--bg-subtle)] font-semibold text-[var(--accent-text)]'
                      : 'text-[var(--text-primary)]'
                  }`}
                >
                  <span className="flex min-w-0 items-center gap-2 truncate font-medium">
                    {v.colour_hex && (
                      <span
                        className="h-2.5 w-2.5 shrink-0 rounded-full border border-slate-400/50"
                        style={{ backgroundColor: v.colour_hex }}
                      />
                    )}
                    <span className="truncate">{v.colour}</span>
                  </span>
                  <span className="shrink-0 text-[11px] text-[var(--text-muted)]">
                    Stk: {formatQuantity(v.current_stock)}
                    {vPrice}
                  </span>
                </button>
              );
            })}
            {filteredColourVariants.length === 0 && (
              <div className="px-3 py-2 text-xs text-[var(--text-muted)]">
                No matching colour.
              </div>
            )}
          </div>
        )}
      </div>
    </div>
  );
}
