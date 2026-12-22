export function PageHeader({ title, description, actions, children, className = '' }) {
  return (
    <div
      className={`sticky -top-6 z-20 -mx-6 border-b border-[var(--border-color)] bg-[var(--bg-canvas)]/95 px-6 py-4 backdrop-blur-sm ${className}`}
    >
      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div className="min-w-0">
          <h1 className="text-2xl font-semibold tracking-tight text-[var(--text-primary)]">
            {title}
          </h1>
          {description && (
            <p className="mt-1 text-sm text-[var(--text-muted)]">{description}</p>
          )}
        </div>
        {actions && (
          <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div>
        )}
      </div>
      {children && <div className="mt-4">{children}</div>}
    </div>
  );
}
