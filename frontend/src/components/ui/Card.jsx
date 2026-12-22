export function Card({ children, className = '', ...props }) {
  return (
    <div
      className={`rounded-xl border border-[var(--border-color)] bg-[var(--bg-surface)] shadow-2xs ${className}`}
      {...props}
    >
      {children}
    </div>
  );
}

export function CardHeader({ children, className = '' }) {
  return (
    <div
      className={`flex items-start justify-between gap-4 border-b border-[var(--border-color)] px-5 py-4 ${className}`}
    >
      {children}
    </div>
  );
}

export function CardTitle({ children, className = '' }) {
  return (
    <h2 className={`text-base font-semibold text-[var(--text-primary)] ${className}`}>
      {children}
    </h2>
  );
}

export function CardDescription({ children, className = '' }) {
  return (
    <p className={`mt-0.5 text-[13px] text-[var(--text-muted)] ${className}`}>
      {children}
    </p>
  );
}

export function CardContent({ children, className = '' }) {
  return <div className={`px-5 py-4 ${className}`}>{children}</div>;
}

export function CardFooter({ children, className = '' }) {
  return (
    <div
      className={`flex items-center justify-end gap-2 border-t border-[var(--border-color)] px-5 py-3 ${className}`}
    >
      {children}
    </div>
  );
}
