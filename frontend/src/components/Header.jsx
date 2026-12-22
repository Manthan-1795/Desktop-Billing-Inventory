import { useCallback, useEffect, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { AlertTriangle, Bell, ChevronRight, Moon, PackageCheck, Settings, Sun, User } from 'lucide-react';
import { ALL_NAV_ITEMS } from '../config/navigation';
import { useUiStore } from '../stores/uiStore';
import { useAuthStore } from '../stores/authStore';
import { fetchInventorySummary } from '../services/inventoryService';
import { getColourHex } from '../utils/clothingVariants';
import { formatQuantity } from '../utils/formatters';
import { Badge, DropdownMenu, IconButton } from './ui';

export function Header() {
  const { pathname } = useLocation();
  const navigate = useNavigate();
  const theme = useUiStore((s) => s.theme);
  const toggleTheme = useUiStore((s) => s.toggleTheme);
  const token = useAuthStore((s) => s.token);
  const [alerts, setAlerts] = useState([]);
  const [metrics, setMetrics] = useState({});
  const [notifOpen, setNotifOpen] = useState(false);
  const notifRef = useRef(null);

  const loadAlerts = useCallback(() => {
    if (!token) {
      setAlerts([]);
      setMetrics({});
      return;
    }
    fetchInventorySummary()
      .then((res) => {
        setAlerts(res?.alerts || []);
        setMetrics(res?.metrics || {});
      })
      .catch(() => {});
  }, [token]);

  useEffect(() => {
    loadAlerts();
  }, [loadAlerts, pathname]);

  useEffect(() => {
    const onInventoryUpdated = () => loadAlerts();
    window.addEventListener('inventory-updated', onInventoryUpdated);
    return () => window.removeEventListener('inventory-updated', onInventoryUpdated);
  }, [loadAlerts]);

  useEffect(() => {
    const handleOutside = (e) => {
      if (notifRef.current && !notifRef.current.contains(e.target)) {
        setNotifOpen(false);
      }
    };
    document.addEventListener('mousedown', handleOutside);
    return () => document.removeEventListener('mousedown', handleOutside);
  }, []);

  const hasMetricCounts =
    metrics.low_stock_count !== undefined || metrics.out_of_stock_count !== undefined;
  const totalAffectedVariants = hasMetricCounts
    ? Number(metrics.low_stock_count ?? 0) + Number(metrics.out_of_stock_count ?? 0)
    : alerts.reduce(
        (sum, g) => sum + (Array.isArray(g.variants) ? g.variants.length : 1),
        0
      );

  const currentNav =
    ALL_NAV_ITEMS.find((item) => item.path === pathname) || {
      label: 'Page Not Found',
      group: 'Application',
    };

  return (
    <header className="flex h-14 shrink-0 items-center justify-between gap-4 border-b border-[var(--border-color)] bg-[var(--bg-surface)] px-5">
      {/* Breadcrumb / Page Title */}
      <div className="flex min-w-0 items-center gap-1.5 text-sm">
        <span className="hidden text-[var(--text-muted)] sm:inline">
          {currentNav.group}
        </span>
        <ChevronRight className="hidden h-3.5 w-3.5 text-[var(--text-muted)] sm:inline" />
        <span className="truncate font-semibold text-[var(--text-primary)]">
          {currentNav.label}
        </span>
      </div>

      {/* Right Controls */}
      <div className="flex items-center gap-2">
        {/* Variant-Level Stock Notifications */}
        <div ref={notifRef} className="relative">
          <div className="relative">
            <IconButton label="Notifications" onClick={() => setNotifOpen((o) => !o)}>
              <Bell className="h-4 w-4" />
            </IconButton>
            {totalAffectedVariants > 0 && (
              <span className="pointer-events-none absolute -right-0.5 -top-0.5 flex h-4 min-w-[16px] items-center justify-center rounded-full bg-rose-600 px-1 text-[10px] font-bold text-white">
                {totalAffectedVariants > 99 ? '99+' : totalAffectedVariants}
              </span>
            )}
          </div>

          {notifOpen && (
            <div className="absolute right-0 top-full z-40 mt-2 w-96 max-w-[calc(100vw-2rem)] overflow-hidden rounded-xl border border-[var(--border-color)] bg-[var(--bg-surface)] shadow-xl">
              <div className="flex items-center justify-between border-b border-[var(--border-color)] px-4 py-2.5">
                <div>
                  <p className="text-xs font-semibold text-[var(--text-primary)]">
                    Variant Stock Alerts
                  </p>
                  <p className="text-[11px] text-[var(--text-muted)]">
                    {metrics.low_stock_count ?? 0} low · {metrics.out_of_stock_count ?? 0} out of stock
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => {
                    setNotifOpen(false);
                    navigate('/inventory', {
                      state: { scrollToAlerts: Date.now() },
                    });
                  }}
                  className="text-xs font-medium text-[var(--accent-text)] hover:underline"
                >
                  Open Inventory →
                </button>
              </div>

              <div className="max-h-96 overflow-y-auto divide-y divide-[var(--border-color)]">
                {alerts.length === 0 ? (
                  <div className="flex items-center gap-2.5 px-4 py-6 text-xs text-[var(--text-muted)]">
                    <PackageCheck className="h-4 w-4 text-emerald-500" />
                    <span>All variant stock levels are healthy.</span>
                  </div>
                ) : (
                  alerts.slice(0, 8).map((group) => {
                    const vars = group.variants || [];
                    return (
                      <div key={group.product_id || group.id} className="px-4 py-2.5">
                        <div className="flex items-center justify-between gap-2">
                          <p className="truncate text-xs font-semibold text-[var(--text-primary)]">
                            {group.name}
                          </p>
                          <span className="shrink-0 text-[11px] font-medium text-[var(--text-muted)]">
                            {vars.length} {vars.length === 1 ? 'variant' : 'variants'}
                          </span>
                        </div>
                        <div className="mt-1.5 space-y-1">
                          {vars.slice(0, 5).map((v) => (
                            <button
                              key={v.variant_id || v.id}
                              type="button"
                              onClick={() => {
                                setNotifOpen(false);
                                navigate('/inventory', {
                                  state: {
                                    scrollToAlerts: Date.now(),
                                    alertProductId: group.product_id || group.id,
                                  },
                                });
                              }}
                              className="flex w-full items-center justify-between gap-2 rounded-md bg-[var(--bg-subtle)]/50 px-2 py-1 text-left text-[11px] hover:bg-[var(--bg-hover)]"
                            >
                              <span className="flex min-w-0 items-center gap-1.5 truncate text-[var(--text-primary)]">
                                <span
                                  className="h-2 w-2 shrink-0 rounded-full border border-slate-400/50"
                                  style={{ backgroundColor: v.colour_hex || getColourHex(v.colour) }}
                                />
                                <span className="font-medium">
                                  {v.size === 'Default' ? 'Default' : `Size ${v.size}`}
                                </span>
                                <span className="text-[var(--text-muted)]">· {v.colour}</span>
                              </span>
                              <span className="flex shrink-0 items-center gap-1.5">
                                <span className="tabular-nums text-[var(--text-secondary)]">
                                  {formatQuantity(v.current_stock)}/{formatQuantity(v.min_stock_level)}
                                </span>
                                <Badge variant={v.stock_status === 'out_of_stock' ? 'danger' : 'warning'}>
                                  {v.stock_status === 'out_of_stock' ? 'Out' : 'Low'}
                                </Badge>
                              </span>
                            </button>
                          ))}
                          {vars.length > 5 && (
                            <p className="text-[10px] text-[var(--text-muted)]">
                              +{vars.length - 5} more variant(s)
                            </p>
                          )}
                        </div>
                      </div>
                    );
                  })
                )}
              </div>
            </div>
          )}
        </div>

        <IconButton
          label={theme === 'dark' ? 'Switch to light theme' : 'Switch to dark theme'}
          onClick={toggleTheme}
        >
          {theme === 'dark' ? (
            <Sun className="h-4 w-4" />
          ) : (
            <Moon className="h-4 w-4" />
          )}
        </IconButton>

        <DropdownMenu
          trigger={
            <button
              type="button"
              aria-label="User profile menu"
              className="flex items-center gap-2 rounded-lg border border-[var(--border-color)] bg-[var(--bg-surface)] px-2.5 py-1.5 text-xs font-medium text-[var(--text-primary)] transition-colors hover:bg-[var(--bg-hover)] cursor-pointer focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--accent)]"
            >
              <User className="h-3.5 w-3.5 text-[var(--text-muted)]" />
              <span className="hidden sm:inline">Admin</span>
            </button>
          }
          items={[
            {
              label: 'Settings',
              icon: Settings,
              onClick: () => navigate('/settings'),
            },
            { divider: true },
            {
              label: 'Offline Desktop Mode',
              disabled: true,
            },
          ]}
        />
      </div>
    </header>
  );
}
