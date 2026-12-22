export function Tabs({ tabs = [], activeTab, onChange, className = '' }) {
  return (
    <div className={`max-w-full overflow-x-auto ${className}`}>
      <div
        role="tablist"
        className="inline-flex rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)] p-1"
      >
        {tabs.map((tab) => {
          const active = tab.id === activeTab;
          return (
            <button
              key={tab.id}
              type="button"
              role="tab"
              aria-selected={active}
              onClick={() => onChange?.(tab.id)}
              className={`whitespace-nowrap rounded-md px-3 py-1.5 text-[13px] font-medium transition-colors cursor-pointer ${
                active
                  ? 'bg-[var(--bg-surface)] text-[var(--text-primary)] shadow-2xs'
                  : 'text-[var(--text-muted)] hover:text-[var(--text-primary)]'
              }`}
            >
              {tab.label}
            </button>
          );
        })}
      </div>
    </div>
  );
}
