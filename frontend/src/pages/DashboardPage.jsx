import { useCallback, useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
  AlertTriangle,
  ArrowDownLeft,
  ArrowUpRight,
  Calendar,
  FileText,
  IndianRupee,
  PackageCheck,
  RefreshCw,
  ShoppingBag,
  TrendingUp,
} from 'lucide-react';
import {
  Area,
  AreaChart,
  CartesianGrid,
  ResponsiveContainer,
  Tooltip as RechartsTooltip,
  XAxis,
  YAxis,
} from 'recharts';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  EmptyState,
  ErrorState,
  PageHeader,
  Select,
  Table,
} from '../components/ui';
import { fetchDashboardSummary } from '../services/dashboardService';
import { normalizeApiError } from '../services/api';
import { formatCurrency, formatDate, formatQuantity } from '../utils/formatters';

const RANGE_OPTIONS = [
  { value: '7d', label: 'Last 7 days' },
  { value: '30d', label: 'Last 30 days' },
  { value: 'month', label: 'This month' },
  { value: 'year', label: 'This year' },
];

const PAYMENT_BADGE_VARIANT = {
  paid: 'success',
  partial: 'warning',
  unpaid: 'danger',
};

function DashboardSkeleton() {
  return (
    <div className="space-y-6 animate-pulse">
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {Array.from({ length: 6 }).map((_, idx) => (
          <div
            key={idx}
            className="h-24 rounded-xl border border-[var(--border-color)] bg-[var(--bg-surface)] p-5"
          >
            <div className="h-3 w-28 rounded bg-[var(--bg-subtle)]" />
            <div className="mt-3 h-6 w-36 rounded bg-[var(--bg-subtle)]" />
          </div>
        ))}
      </div>
      <div className="grid gap-4 lg:grid-cols-3">
        <div className="h-80 rounded-xl border border-[var(--border-color)] bg-[var(--bg-surface)] lg:col-span-2" />
        <div className="h-80 rounded-xl border border-[var(--border-color)] bg-[var(--bg-surface)]" />
      </div>
    </div>
  );
}

function ChartTooltip({ active, payload, label, currencyCfg }) {
  if (!active || !payload || payload.length === 0) return null;
  const item = payload[0]?.payload;
  const displayLabel =
    item?.date && /^\d{4}-\d{2}-\d{2}$/.test(String(item.date))
      ? formatDate(item.date)
      : label;
  return (
    <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-surface)] px-3 py-2 text-xs shadow-md">
      <p className="font-semibold text-[var(--text-primary)]">{displayLabel}</p>
      <p className="mt-1 text-[var(--text-secondary)]">
        Sales:{' '}
        <strong className="text-[var(--text-primary)]">
          {formatCurrency(item?.total_sales ?? 0, currencyCfg)}
        </strong>
      </p>
      <p className="text-[var(--text-muted)]">
        Invoices: {item?.invoice_count ?? 0}
      </p>
    </div>
  );
}

export default function DashboardPage() {
  const [range, setRange] = useState('7d');
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const loadDashboard = useCallback(async (selectedRange) => {
    setLoading(true);
    setError(null);
    try {
      const response = await fetchDashboardSummary(selectedRange);
      setData(response?.data || null);
    } catch (err) {
      const normalized = normalizeApiError(err);
      setError(normalized.message);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    loadDashboard(range);
  }, [loadDashboard, range]);

  const currencyCfg = {
    locale: data?.currency?.locale || 'en-IN',
    currency: data?.currency?.code || 'INR',
  };

  const summary = data?.summary || {};
  const salesTrend = data?.sales_trend || [];
  const lowStockProducts = data?.low_stock_products || [];
  const recentSales = data?.recent_sales || [];
  const recentPurchases = data?.recent_purchases || [];

  const hasChartSales = salesTrend.some((pt) => Number(pt.total_sales) > 0);

  const kpiCards = [
    {
      label: "Today's Total Sales",
      value: formatCurrency(summary.today_sales, currencyCfg),
      icon: IndianRupee,
    },
    {
      label: "Today's Invoices",
      value: String(summary.today_invoice_count ?? 0),
      icon: FileText,
    },
    {
      label: 'Monthly Sales',
      value: formatCurrency(summary.month_sales, currencyCfg),
      icon: TrendingUp,
    },
    {
      label: 'Monthly Purchases',
      value: formatCurrency(summary.month_purchases, currencyCfg),
      icon: ShoppingBag,
    },
    {
      label: 'Customer Receivables',
      value: formatCurrency(summary.customer_receivables, currencyCfg),
      icon: ArrowDownLeft,
    },
    {
      label: 'Supplier Payables',
      value: formatCurrency(summary.supplier_payables, currencyCfg),
      icon: ArrowUpRight,
    },
  ];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Dashboard"
        description="Real-time local business summary, sales trend, stock alerts, and recent activity."
        actions={
          <>
            <div className="w-40">
              <Select
                aria-label="Sales trend date range"
                value={range}
                onChange={(e) => setRange(e.target.value)}
                options={RANGE_OPTIONS}
              />
            </div>
            <Button
              variant="outline"
              size="md"
              onClick={() => loadDashboard(range)}
              loading={loading}
            >
              <RefreshCw className="h-3.5 w-3.5" />
              Refresh
            </Button>
          </>
        }
      />

      {loading && !data ? (
        <DashboardSkeleton />
      ) : error && !data ? (
        <ErrorState
          title="Unable to load dashboard"
          description={error}
          onRetry={() => loadDashboard(range)}
        />
      ) : (
        <div className="space-y-6">
          {error && (
            <ErrorState
              title="Refresh failed"
              description={error}
              onRetry={() => loadDashboard(range)}
            />
          )}

          {/* KPI Summary Cards */}
          <section
            aria-label="Business summary"
            className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3"
          >
            {kpiCards.map((card) => {
              const Icon = card.icon;
              return (
                <Card key={card.label}>
                  <CardContent className="flex items-center justify-between gap-4">
                    <div className="min-w-0">
                      <p className="text-xs font-medium text-[var(--text-muted)]">
                        {card.label}
                      </p>
                      <p className="mt-1.5 truncate text-xl font-semibold tracking-tight text-[var(--text-primary)] tabular-nums">
                        {card.value}
                      </p>
                    </div>
                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-[var(--accent-soft)] text-[var(--accent-text)]">
                      <Icon className="h-5 w-5" />
                    </div>
                  </CardContent>
                </Card>
              );
            })}
          </section>

          {/* Sales Analytics & Low Stock Alerts */}
          <section className="grid gap-4 lg:grid-cols-3">
            <Card className="lg:col-span-2">
              <CardHeader>
                <div>
                  <CardTitle>Sales Trend</CardTitle>
                  <CardDescription>
                    {RANGE_OPTIONS.find((o) => o.value === range)?.label || 'Sales'} revenue from finalized invoices
                  </CardDescription>
                </div>
                <Badge variant="neutral">
                  <Calendar className="h-3 w-3" />
                  {RANGE_OPTIONS.find((o) => o.value === range)?.label}
                </Badge>
              </CardHeader>
              <CardContent>
                {salesTrend.length === 0 ? (
                  <EmptyState
                    icon={TrendingUp}
                    title="No sales trend data"
                    description="Sales data will appear once invoices are finalized."
                  />
                ) : (
                  <div className="space-y-2">
                    <div className="h-64 w-full">
                      <ResponsiveContainer width="100%" height="100%">
                        <AreaChart
                          data={salesTrend}
                          margin={{ top: 8, right: 12, left: 4, bottom: 0 }}
                        >
                          <defs>
                            <linearGradient id="salesFill" x1="0" y1="0" x2="0" y2="1">
                              <stop offset="5%" stopColor="#2563eb" stopOpacity={0.22} />
                              <stop offset="95%" stopColor="#2563eb" stopOpacity={0} />
                            </linearGradient>
                          </defs>
                          <CartesianGrid
                            strokeDasharray="3 3"
                            stroke="var(--border-color)"
                            vertical={false}
                          />
                          <XAxis
                            dataKey="label"
                            tick={{ fontSize: 11, fill: 'var(--text-muted)' }}
                            tickLine={false}
                            axisLine={false}
                            minTickGap={16}
                            tickFormatter={(val, idx) => {
                              const pt = salesTrend[idx];
                              if (pt?.date && /^\d{4}-\d{2}-\d{2}$/.test(String(pt.date)) && range !== 'year') {
                                return formatDate(pt.date);
                              }
                              return val;
                            }}
                          />
                          <YAxis
                            tick={{ fontSize: 11, fill: 'var(--text-muted)' }}
                            tickLine={false}
                            axisLine={false}
                            width={64}
                            domain={hasChartSales ? [0, 'auto'] : [0, 1000]}
                            tickFormatter={(val) =>
                              new Intl.NumberFormat(currencyCfg.locale, {
                                notation: 'compact',
                                maximumFractionDigits: 1,
                              }).format(val)
                            }
                          />
                          <RechartsTooltip
                            content={<ChartTooltip currencyCfg={currencyCfg} />}
                          />
                          <Area
                            type="monotone"
                            dataKey="total_sales"
                            stroke="#2563eb"
                            strokeWidth={2}
                            fill="url(#salesFill)"
                            activeDot={{ r: 4 }}
                          />
                        </AreaChart>
                      </ResponsiveContainer>
                    </div>
                    {!hasChartSales && (
                      <p className="text-center text-xs text-[var(--text-muted)]">
                        No finalized sales recorded in this date range.
                      </p>
                    )}
                  </div>
                )}
              </CardContent>
            </Card>

            <Card className="flex flex-col">
              <CardHeader className="py-3">
                <div>
                  <CardTitle>Low-Stock Alerts</CardTitle>
                  <CardDescription>
                    {summary.low_stock_variant_count ?? 0} low · {summary.out_of_stock_variant_count ?? 0} out of stock
                  </CardDescription>
                </div>
                <Link
                  to="/inventory"
                  className="shrink-0 text-xs font-medium text-[var(--accent-text)] hover:underline"
                >
                  View All
                </Link>
              </CardHeader>
              <CardContent className="flex-1 px-4 py-3">
                {(() => {
                  const flatAlerts = [];
                  for (const item of lowStockProducts) {
                    const vars = item.variants || [];
                    if (vars.length > 0) {
                      for (const v of vars) {
                        flatAlerts.push({
                          key: `${item.id}-${v.variant_id || v.id}`,
                          name: item.name,
                          variantLabel: `${v.size === 'Default' ? 'Default' : `Size ${v.size}`} · ${v.colour}`,
                          current: v.current_stock,
                          min: v.min_stock_level,
                          unit: item.unit_short_name,
                          status: v.stock_status,
                        });
                      }
                    } else {
                      flatAlerts.push({
                        key: `prod-${item.id}`,
                        name: item.name,
                        variantLabel: `SKU: ${item.sku}`,
                        current: item.current_stock,
                        min: item.min_stock_level,
                        unit: item.unit_short_name,
                        status: item.stock_status,
                      });
                    }
                  }

                  if (flatAlerts.length === 0) {
                    return (
                      <EmptyState
                        icon={PackageCheck}
                        title="All stock levels healthy"
                        description="No active variants are below minimum stock."
                        className="py-6"
                      />
                    );
                  }

                  const visibleAlerts = flatAlerts.slice(0, 5);
                  const totalVariantAlerts =
                    Number(summary.low_stock_variant_count ?? 0) +
                    Number(summary.out_of_stock_variant_count ?? 0);
                  const totalCount = Math.max(flatAlerts.length, totalVariantAlerts);

                  return (
                    <div className="flex h-full flex-col justify-between gap-2">
                      <ul className="divide-y divide-[var(--border-color)]">
                        {visibleAlerts.map((a) => (
                          <li
                            key={a.key}
                            className="flex items-center justify-between gap-2 py-2 first:pt-0 last:pb-0"
                          >
                            <div className="min-w-0">
                              <p className="truncate text-xs font-semibold text-[var(--text-primary)]">
                                {a.name}
                              </p>
                              <p className="truncate text-[11px] text-[var(--text-muted)]">
                                {a.variantLabel}
                              </p>
                            </div>
                            <div className="flex shrink-0 items-center gap-2">
                              <span
                                title={`Current: ${formatQuantity(a.current)} ${a.unit} | Min: ${formatQuantity(a.min)} ${a.unit}`}
                                className="text-[11px] font-medium tabular-nums text-[var(--text-secondary)]"
                              >
                                {formatQuantity(a.current)}/{formatQuantity(a.min)}
                              </span>
                              <span
                                className={`inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-semibold ${
                                  a.status === 'out_of_stock'
                                    ? 'bg-rose-100 text-rose-700 dark:bg-rose-950/60 dark:text-rose-300'
                                    : 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                }`}
                              >
                                {a.status === 'out_of_stock' ? 'Out' : 'Low'}
                              </span>
                            </div>
                          </li>
                        ))}
                      </ul>
                      {totalCount > visibleAlerts.length && (
                        <Link
                          to="/inventory"
                          className="block border-t border-[var(--border-color)] pt-2 text-center text-xs font-medium text-[var(--accent-text)] hover:underline"
                        >
                          See All Alerts ({totalCount}) →
                        </Link>
                      )}
                    </div>
                  );
                })()}
              </CardContent>
            </Card>
          </section>

          {/* Recent Sales & Recent Purchases */}
          <section className="grid gap-4 lg:grid-cols-2">
            <Card>
              <CardHeader>
                <div>
                  <CardTitle>Recent Sales</CardTitle>
                  <CardDescription>Latest 5 finalized invoices</CardDescription>
                </div>
                <Link
                  to="/invoices"
                  className="text-xs font-medium text-[var(--accent-text)] hover:underline"
                >
                  All Invoices
                </Link>
              </CardHeader>
              <CardContent className="p-0">
                <Table
                  className="rounded-none border-0"
                  emptyMessage="No finalized invoices recorded yet."
                  columns={[
                    { key: 'invoice_number', header: 'Invoice #' },
                    { key: 'customer_name', header: 'Customer' },
                    {
                      key: 'invoice_date',
                      header: 'Date',
                      render: (row) => formatDate(row.invoice_date),
                    },
                    {
                      key: 'total_amount',
                      header: 'Total',
                      align: 'right',
                      render: (row) => formatCurrency(row.total_amount, currencyCfg),
                    },
                    {
                      key: 'payment_status',
                      header: 'Status',
                      render: (row) => (
                        <Badge
                          variant={
                            PAYMENT_BADGE_VARIANT[row.payment_status] || 'neutral'
                          }
                        >
                          {row.payment_status}
                        </Badge>
                      ),
                    },
                  ]}
                  data={recentSales}
                />
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <div>
                  <CardTitle>Recent Purchases</CardTitle>
                  <CardDescription>Latest 5 received purchases</CardDescription>
                </div>
                <Link
                  to="/purchases"
                  className="text-xs font-medium text-[var(--accent-text)] hover:underline"
                >
                  All Purchases
                </Link>
              </CardHeader>
              <CardContent className="p-0">
                <Table
                  className="rounded-none border-0"
                  emptyMessage="No received purchases recorded yet."
                  columns={[
                    { key: 'purchase_number', header: 'Purchase #' },
                    { key: 'supplier_name', header: 'Supplier' },
                    {
                      key: 'purchase_date',
                      header: 'Date',
                      render: (row) => formatDate(row.purchase_date),
                    },
                    {
                      key: 'total_amount',
                      header: 'Total',
                      align: 'right',
                      render: (row) => formatCurrency(row.total_amount, currencyCfg),
                    },
                    {
                      key: 'payment_status',
                      header: 'Status',
                      render: (row) => (
                        <Badge
                          variant={
                            PAYMENT_BADGE_VARIANT[row.payment_status] || 'neutral'
                          }
                        >
                          {row.payment_status}
                        </Badge>
                      ),
                    },
                  ]}
                  data={recentPurchases}
                />
              </CardContent>
            </Card>
          </section>
        </div>
      )}
    </div>
  );
}
