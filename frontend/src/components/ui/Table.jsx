import { ChevronLeft, ChevronRight } from 'lucide-react';
import { Button } from './Button';

export function Table({
  columns = [],
  data = [],
  keyField = 'id',
  emptyMessage = 'No records available.',
  stickyHeader = true,
  className = '',
}) {
  return (
    <div
      className={`overflow-auto rounded-xl border border-[var(--border-color)] bg-[var(--bg-surface)] ${
        stickyHeader ? 'max-h-[calc(100vh-280px)]' : ''
      } ${className}`}
    >
      <table className="w-full border-collapse text-left text-sm">
        <thead>
          <tr className="border-b border-[var(--border-color)] bg-[var(--bg-subtle)]">
            {columns.map((col) => (
              <th
                key={col.key}
                className={`bg-[var(--bg-subtle)] px-4 py-3 text-[13px] font-semibold tracking-wide text-[var(--text-muted)] uppercase ${
                  stickyHeader ? 'sticky top-0 z-10 shadow-[inset_0_-1px_0_var(--border-color)]' : ''
                } ${col.align === 'right' ? 'text-right' : ''}`}
              >
                {col.header}
              </th>
            ))}
          </tr>
        </thead>
        <tbody className="divide-y divide-[var(--border-color)]">
          {data.length === 0 ? (
            <tr>
              <td
                colSpan={columns.length}
                className="px-4 py-10 text-center text-sm text-[var(--text-muted)]"
              >
                {emptyMessage}
              </td>
            </tr>
          ) : (
            data.map((row, idx) => (
              <tr
                key={row[keyField] ?? idx}
                className="transition-colors hover:bg-[var(--bg-hover)]/60"
              >
                {columns.map((col) => (
                  <td
                    key={col.key}
                    className={`px-4 py-3 text-[var(--text-primary)] ${
                      col.align === 'right' ? 'text-right tabular-nums' : ''
                    }`}
                  >
                    {col.render ? col.render(row) : row[col.key]}
                  </td>
                ))}
              </tr>
            ))
          )}
        </tbody>
      </table>
    </div>
  );
}

export function Pagination({
  page = 1,
  totalPages = 1,
  onPageChange,
  className = '',
}) {
  const safeTotal = Math.max(1, totalPages);
  return (
    <div className={`flex items-center justify-between gap-4 text-[13px] text-[var(--text-muted)] ${className}`}>
      <span>
        Page <strong className="text-[var(--text-primary)]">{page}</strong> of{' '}
        <strong className="text-[var(--text-primary)]">{safeTotal}</strong>
      </span>
      <div className="flex items-center gap-1.5">
        <Button
          variant="outline"
          size="sm"
          disabled={page <= 1}
          onClick={() => onPageChange?.(page - 1)}
        >
          <ChevronLeft className="h-3.5 w-3.5" />
          Previous
        </Button>
        <Button
          variant="outline"
          size="sm"
          disabled={page >= safeTotal}
          onClick={() => onPageChange?.(page + 1)}
        >
          Next
          <ChevronRight className="h-3.5 w-3.5" />
        </Button>
      </div>
    </div>
  );
}
