import { useState } from 'react';

export function Tooltip({ content, children, position = 'right', enabled = true }) {
  const [visible, setVisible] = useState(false);

  if (!enabled || !content) {
    return children;
  }

  const posClasses =
    position === 'right'
      ? 'left-full top-1/2 ml-2.5 -translate-y-1/2'
      : 'bottom-full left-1/2 mb-2 -translate-x-1/2';

  return (
    <div
      className="relative inline-flex"
      onMouseEnter={() => setVisible(true)}
      onMouseLeave={() => setVisible(false)}
      onFocus={() => setVisible(true)}
      onBlur={() => setVisible(false)}
    >
      {children}
      {visible && (
        <div
          role="tooltip"
          className={`pointer-events-none absolute z-50 whitespace-nowrap rounded-md bg-slate-900 px-2.5 py-1 text-xs font-medium text-white shadow-md dark:bg-slate-700 ${posClasses}`}
        >
          {content}
        </div>
      )}
    </div>
  );
}
