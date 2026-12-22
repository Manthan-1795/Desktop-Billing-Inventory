import { AlertCircle, CheckCircle2, Info, X, AlertTriangle } from 'lucide-react';
import { useToastStore } from '../../stores/toastStore';

const TOAST_STYLES = {
  info: {
    icon: Info,
    accent: 'text-blue-600 dark:text-blue-400',
  },
  success: {
    icon: CheckCircle2,
    accent: 'text-emerald-600 dark:text-emerald-400',
  },
  warning: {
    icon: AlertTriangle,
    accent: 'text-amber-600 dark:text-amber-400',
  },
  error: {
    icon: AlertCircle,
    accent: 'text-rose-600 dark:text-rose-400',
  },
};

export function ToastContainer() {
  const toasts = useToastStore((s) => s.toasts);
  const removeToast = useToastStore((s) => s.removeToast);

  if (toasts.length === 0) return null;

  return (
    <div
      aria-live="polite"
      className="fixed right-4 bottom-4 z-50 flex w-full max-w-sm flex-col gap-2"
    >
      {toasts.map((toast) => {
        const cfg = TOAST_STYLES[toast.variant] || TOAST_STYLES.info;
        const Icon = cfg.icon;
        return (
          <div
            key={toast.id}
            role="status"
            className="flex items-start gap-3 rounded-xl border border-[var(--border-color)] bg-[var(--bg-surface)] p-3.5 shadow-lg"
          >
            <Icon className={`mt-0.5 h-4 w-4 shrink-0 ${cfg.accent}`} />
            <div className="min-w-0 flex-1">
              <p className="text-xs font-semibold text-[var(--text-primary)]">
                {toast.title}
              </p>
              {toast.description && (
                <p className="mt-0.5 text-xs text-[var(--text-muted)]">
                  {toast.description}
                </p>
              )}
            </div>
            <button
              type="button"
              onClick={() => removeToast(toast.id)}
              aria-label="Dismiss notification"
              className="rounded p-0.5 text-[var(--text-muted)] hover:text-[var(--text-primary)] cursor-pointer"
            >
              <X className="h-3.5 w-3.5" />
            </button>
          </div>
        );
      })}
    </div>
  );
}
