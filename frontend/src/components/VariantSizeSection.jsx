import { getColourHex } from '../utils/clothingVariants';

export function VariantSizeSection({ size, count, badge, stockHeading, priceHeading, quantityHeading, children }) {
  return (
    <div className="overflow-clip rounded-lg border border-[var(--border-color)] bg-[var(--bg-surface)]">
      <div className="sticky top-0 z-10 flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-color)] bg-[var(--bg-subtle)] px-3 py-1.5">
        <span className="text-xs font-semibold text-[var(--text-primary)]">Size {size}</span>
        <div className="flex items-center gap-2 text-[11px] text-[var(--text-muted)]">
          {badge}
          <span>{count} {count === 1 ? 'colour' : 'colours'}</span>
        </div>
      </div>
      <table aria-label={'Size ' + size} className={stockHeading ? 'w-full table-fixed border-collapse text-xs' : 'w-full border-collapse text-xs'}>
        <thead>
          <tr className="border-b border-[var(--border-color)] bg-[var(--bg-subtle)]/20 text-[11px] text-[var(--text-muted)]">
            <th scope="col" className="px-3 py-1 text-left font-medium">Colour</th>
            {stockHeading && <th scope="col" className="w-1/5 px-2 py-1 text-center font-medium">{stockHeading}</th>}
            {priceHeading && <th scope="col" className="px-3 py-1 text-right font-medium">{priceHeading}</th>}
            <th scope="col" className="px-3 py-1 text-right font-medium">{quantityHeading}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-[var(--border-color)]/70">{children}</tbody>
      </table>
    </div>
  );
}

export function VariantColour({ colour, children }) {
  return (
    <td className="px-3 py-1.5">
      <span className="inline-flex flex-wrap items-center gap-x-2 gap-y-0.5 font-medium text-[var(--text-primary)]">
        <span className="inline-flex items-center gap-2">
          <span className="h-2.5 w-2.5 shrink-0 rounded-full border border-slate-400/50"
            style={{ backgroundColor: getColourHex(colour) }} />
          {colour}
        </span>
        {children}
      </span>
    </td>
  );
}

export function VariantQuantity({ size, colour, ...props }) {
  return (
    <td className="px-3 py-1.5 text-right">
      <input
        type="number"
        min="0"
        step="1"
        aria-label={'Quantity ' + size + ' ' + colour}
        placeholder="0"
        className="h-8 w-16 rounded border border-[var(--border-color)] bg-[var(--bg-surface)] px-2 text-right text-xs font-medium tabular-nums focus:border-blue-500 focus:outline-none disabled:bg-[var(--bg-subtle)] disabled:text-[var(--text-muted)] sm:w-24"
        {...props}
      />
    </td>
  );
}
