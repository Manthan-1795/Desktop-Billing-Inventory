import { useCallback, useEffect, useState } from 'react';
import { Download, FileSpreadsheet, RefreshCw } from 'lucide-react';
import {
  Bar,
  BarChart,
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
  ErrorState,
  Input,
  LoadingSpinner,
  PageHeader,
  Pagination,
  SearchInput,
  Select,
  Table,
  Tabs,
} from '../components/ui';
import {
  downloadReportPdf,
  exportRowsToCsv,
  fetchReport,
} from '../services/reportService';
import { fetchCategories } from '../services/inventoryService';
import { fetchExpenseCategories } from '../services/financeService';
import { normalizeApiError } from '../services/api';
import { formatCurrency, formatDate, formatQuantity } from '../utils/formatters';
import { getColourHex } from '../utils/clothingVariants';

const REPORT_TABS = [
  { id: 'sales', label: 'Sales' },
  { id: 'purchases', label: 'Purchases' },
  { id: 'inventory', label: 'Inventory' },
  { id: 'profit-loss', label: 'Profit & Loss' },
  { id: 'gst', label: 'GST' },
  { id: 'customer-outstanding', label: 'Customer Due' },
  { id: 'supplier-outstanding', label: 'Supplier Due' },
  { id: 'expenses', label: 'Expenses' },
];

function getDefaultDates() {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return { from: `${y}-${m}-01`, to: `${y}-${m}-${d}` };
}

export default function ReportsPage() {
  const defaults = getDefaultDates();
  const [activeTab, setActiveTab] = useState('sales');
  const [dateFrom, setDateFrom] = useState(defaults.from);
  const [dateTo, setDateTo] = useState(defaults.to);
  const [groupBy, setGroupBy] = useState('day');
  const [search, setSearch] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [expCategoryId, setExpCategoryId] = useState('');
  const [page, setPage] = useState(1);

  const [categories, setCategories] = useState([]);
  const [expCategories, setExpCategories] = useState([]);
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  useEffect(() => {
    Promise.all([fetchCategories(), fetchExpenseCategories()])
      .then(([cats, expCats]) => {
        setCategories(cats || []);
        setExpCategories(expCats || []);
      })
      .catch(() => {});
  }, []);

  const loadReport = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const params = {
        date_from: dateFrom || undefined,
        date_to: dateTo || undefined,
        group_by: activeTab === 'expenses' && groupBy === 'week' ? 'day' : groupBy,
        search: search || undefined,
        category_id: activeTab === 'inventory' && categoryId ? categoryId : undefined,
        expense_category_id: activeTab === 'expenses' && expCategoryId ? expCategoryId : undefined,
        page,
        per_page: 12,
      };
      const res = await fetchReport(activeTab, params);
      setData(res);
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [activeTab, dateFrom, dateTo, groupBy, search, categoryId, expCategoryId, page]);

  useEffect(() => {
    loadReport();
  }, [loadReport]);

  const handleExportCsv = () => {
    if (!data) return;
    if (activeTab === 'sales' && data.by_product?.items) {
      exportRowsToCsv(
        `sales-by-product-${dateFrom}-to-${dateTo}.csv`,
        [
          { key: 'product_name', header: 'Product' },
          { key: 'sku', header: 'SKU' },
          { key: 'quantity_sold', header: 'Qty Sold' },
          { key: 'taxable_amount', header: 'Taxable' },
          { key: 'gst_amount', header: 'GST' },
          { key: 'total_amount', header: 'Total' },
        ],
        data.by_product.items
      );
    } else if (activeTab === 'purchases' && data.by_supplier?.items) {
      exportRowsToCsv(
        `purchases-by-supplier-${dateFrom}-to-${dateTo}.csv`,
        [
          { key: 'supplier_name', header: 'Supplier' },
          { key: 'purchase_count', header: 'Count' },
          { key: 'taxable_amount', header: 'Taxable' },
          { key: 'gst_amount', header: 'GST' },
          { key: 'total_amount', header: 'Total' },
        ],
        data.by_supplier.items
      );
    } else if (activeTab === 'inventory' && data.items) {
      exportRowsToCsv(
        `inventory-valuation-${dateTo}.csv`,
        [
          { key: 'name', header: 'Product' },
          { key: 'sku', header: 'SKU' },
          { key: 'category_name', header: 'Category' },
          { key: 'current_stock', header: 'Stock' },
          { key: 'cost_price', header: 'Cost Price' },
          { key: 'stock_value', header: 'Stock Value' },
        ],
        data.items
      );
    } else if (activeTab === 'customer-outstanding' && data.items) {
      exportRowsToCsv(
        `customer-outstanding.csv`,
        [
          { key: 'invoice_number', header: 'Invoice #' },
          { key: 'customer_name', header: 'Customer' },
          { key: 'invoice_date', header: 'Date' },
          { key: 'total_amount', header: 'Total' },
          { key: 'paid_amount', header: 'Paid' },
          { key: 'returned_amount', header: 'Returned' },
          { key: 'outstanding_amount', header: 'Outstanding' },
        ],
        data.items
      );
    } else if (activeTab === 'supplier-outstanding' && data.items) {
      exportRowsToCsv(
        `supplier-outstanding.csv`,
        [
          { key: 'purchase_number', header: 'Purchase #' },
          { key: 'supplier_name', header: 'Supplier' },
          { key: 'purchase_date', header: 'Date' },
          { key: 'total_amount', header: 'Total' },
          { key: 'paid_amount', header: 'Paid' },
          { key: 'returned_amount', header: 'Returned' },
          { key: 'outstanding_amount', header: 'Outstanding' },
        ],
        data.items
      );
    } else if (activeTab === 'expenses' && data.by_category) {
      exportRowsToCsv(
        `expenses-by-category-${dateFrom}-to-${dateTo}.csv`,
        [
          { key: 'category_name', header: 'Category' },
          { key: 'expense_count', header: 'Count' },
          { key: 'total_amount', header: 'Total' },
        ],
        data.by_category
      );
    } else if (activeTab === 'gst' && data.sales_by_tax_type) {
      exportRowsToCsv(
        `gst-sales-by-tax-type-${dateFrom}-to-${dateTo}.csv`,
        [
          { key: 'tax_type', header: 'Tax Type' },
          { key: 'taxable_amount', header: 'Taxable' },
          { key: 'cgst_amount', header: 'CGST' },
          { key: 'sgst_amount', header: 'SGST' },
          { key: 'igst_amount', header: 'IGST' },
          { key: 'total_amount', header: 'Total' },
        ],
        data.sales_by_tax_type
      );
    }
  };

  const showDateRange = !['customer-outstanding', 'supplier-outstanding'].includes(activeTab);

  return (
    <div className="space-y-6">
      <PageHeader
        title="Reports & Analytics"
        description="Authoritative business reports, GST summaries, P&L, and offline CSV/PDF exports."
        actions={
          <>
            <Button variant="outline" size="md" onClick={handleExportCsv} disabled={!data}>
              <FileSpreadsheet className="h-4 w-4" />
              Export CSV
            </Button>
            <Button
              variant="outline"
              size="md"
              onClick={() => downloadReportPdf(activeTab, { date_from: dateFrom, date_to: dateTo, group_by: groupBy })}
            >
              <Download className="h-4 w-4" />
              Export PDF
            </Button>
            <Button size="md" onClick={loadReport} loading={loading}>
              <RefreshCw className="h-4 w-4" />
              Refresh
            </Button>
          </>
        }
      />

      <div className="overflow-x-auto pb-1">
        <Tabs
          activeTab={activeTab}
          onChange={(t) => {
            setActiveTab(t);
            setPage(1);
            setSearch('');
          }}
          tabs={REPORT_TABS}
        />
      </div>

      {/* Filters */}
      <div className="grid gap-3 md:grid-cols-5">
        {showDateRange && (
          <>
            <Input
              type="date"
              label="From"
              max={dateTo || undefined}
              value={dateFrom}
              onChange={(e) => {
                setDateFrom(e.target.value);
                setPage(1);
              }}
            />
            <Input
              type="date"
              label="To"
              min={dateFrom || undefined}
              value={dateTo}
              onChange={(e) => {
                setDateTo(e.target.value);
                setPage(1);
              }}
            />
          </>
        )}
        {['sales', 'purchases', 'expenses'].includes(activeTab) && (
          <Select
            label="Group By"
            value={activeTab === 'expenses' && groupBy === 'week' ? 'day' : groupBy}
            onChange={(e) => setGroupBy(e.target.value)}
            options={
              activeTab === 'expenses'
                ? [
                    { value: 'day', label: 'Daily' },
                    { value: 'month', label: 'Monthly' },
                  ]
                : [
                    { value: 'day', label: 'Daily' },
                    { value: 'week', label: 'Weekly' },
                    { value: 'month', label: 'Monthly' },
                  ]
            }
          />
        )}
        {activeTab === 'inventory' && (
          <Select
            label="Category"
            value={categoryId}
            onChange={(e) => {
              setCategoryId(e.target.value);
              setPage(1);
            }}
            placeholder="All Categories"
            options={categories.map((c) => ({ value: String(c.id), label: c.name }))}
          />
        )}
        {activeTab === 'expenses' && (
          <Select
            label="Expense Category"
            value={expCategoryId}
            onChange={(e) => setExpCategoryId(e.target.value)}
            placeholder="All Categories"
            options={expCategories.map((c) => ({ value: String(c.id), label: c.name }))}
          />
        )}
        {['sales', 'purchases', 'inventory', 'customer-outstanding', 'supplier-outstanding'].includes(activeTab) && (
          <div className="flex items-end">
            <SearchInput
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                setPage(1);
              }}
              onClear={() => {
                setSearch('');
                setPage(1);
              }}
              placeholder="Search..."
              className="w-full"
            />
          </div>
        )}
      </div>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Generating report..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadReport} />
      ) : data ? (
        <div className="space-y-6">
          {activeTab === 'sales' && (
            <>
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Finalized Invoices</p><p className="mt-1 text-xl font-semibold">{data.summary?.invoice_count ?? 0}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Gross Sales</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.gross_sales)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Sales Returns</p><p className="mt-1 text-xl font-semibold text-rose-600">{formatCurrency(data.summary?.sales_returns)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Net Sales</p><p className="mt-1 text-xl font-semibold text-emerald-600">{formatCurrency(data.summary?.net_sales)}</p></CardContent></Card>
              </div>
              {data.trend?.length > 0 && (
                <Card>
                  <CardHeader><CardTitle>Sales Trend</CardTitle></CardHeader>
                  <CardContent>
                    <div className="h-56 w-full">
                      <ResponsiveContainer width="100%" height="100%">
                        <BarChart data={data.trend}>
                          <CartesianGrid strokeDasharray="3 3" stroke="var(--border-color)" vertical={false} />
                          <XAxis
                            dataKey="period_key"
                            tick={{ fontSize: 11, fill: 'var(--text-muted)' }}
                            tickFormatter={(v) =>
                              /^\d{4}-\d{2}-\d{2}$/.test(String(v)) ? formatDate(v) : v
                            }
                          />
                          <YAxis tick={{ fontSize: 11, fill: 'var(--text-muted)' }} />
                          <RechartsTooltip
                            labelFormatter={(v) =>
                              /^\d{4}-\d{2}-\d{2}$/.test(String(v)) ? formatDate(v) : v
                            }
                          />
                          <Bar dataKey="total_amount" fill="#2563eb" radius={[4, 4, 0, 0]} />
                        </BarChart>
                      </ResponsiveContainer>
                    </div>
                  </CardContent>
                </Card>
              )}
              <Table
                emptyMessage="No product sales in this range."
                columns={[
                  { key: 'product_name', header: 'Product' },
                  { key: 'sku', header: 'SKU' },
                  { key: 'quantity_sold', header: 'Qty', align: 'right', render: (r) => `${formatQuantity(r.quantity_sold)} ${r.unit_short_name}` },
                  { key: 'taxable_amount', header: 'Taxable', align: 'right', render: (r) => formatCurrency(r.taxable_amount) },
                  { key: 'gst_amount', header: 'GST', align: 'right', render: (r) => formatCurrency(r.gst_amount) },
                  { key: 'total_amount', header: 'Total', align: 'right', render: (r) => formatCurrency(r.total_amount) },
                ]}
                data={data.by_product?.items || []}
              />
              <Pagination page={data.by_product?.pagination?.page || 1} totalPages={data.by_product?.pagination?.total_pages || 1} onPageChange={setPage} />
            </>
          )}

          {activeTab === 'purchases' && (
            <>
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Received Purchases</p><p className="mt-1 text-xl font-semibold">{data.summary?.purchase_count ?? 0}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Gross Purchases</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.gross_purchases)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Purchase Returns</p><p className="mt-1 text-xl font-semibold text-amber-600">{formatCurrency(data.summary?.purchase_returns)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Net Purchases</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.net_purchases)}</p></CardContent></Card>
              </div>
              <Table
                emptyMessage="No supplier purchases in this range."
                columns={[
                  { key: 'supplier_name', header: 'Supplier' },
                  { key: 'purchase_count', header: 'Bills', align: 'right' },
                  { key: 'taxable_amount', header: 'Taxable', align: 'right', render: (r) => formatCurrency(r.taxable_amount) },
                  { key: 'gst_amount', header: 'GST', align: 'right', render: (r) => formatCurrency(r.gst_amount) },
                  { key: 'total_amount', header: 'Total', align: 'right', render: (r) => formatCurrency(r.total_amount) },
                ]}
                data={data.by_supplier?.items || []}
              />
              <Pagination page={data.by_supplier?.pagination?.page || 1} totalPages={data.by_supplier?.pagination?.total_pages || 1} onPageChange={setPage} />
            </>
          )}

          {activeTab === 'inventory' && (
            <>
              <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Active Products</p><p className="mt-1 text-xl font-semibold">{data.summary?.active_products ?? 0}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Low / Out of Stock</p><p className="mt-1 text-xl font-semibold">{(Number(data.summary?.low_stock_count ?? 0)) + (Number(data.summary?.out_of_stock_count ?? 0))}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Cost Valuation (Current)</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.total_cost_valuation)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Retail Valuation</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.total_retail_valuation)}</p></CardContent></Card>
              </div>
              <p className="text-xs text-[var(--text-muted)]">{data.valuation_note}</p>
              <Table
                emptyMessage="No active products found."
                columns={[
                  { key: 'name', header: 'Product' },
                  { key: 'sku', header: 'SKU' },
                  { key: 'category_name', header: 'Category' },
                  { key: 'current_stock', header: 'Stock', align: 'right', render: (r) => `${formatQuantity(r.current_stock)} ${r.unit_short_name}` },
                  { key: 'cost_price', header: 'Cost', align: 'right', render: (r) => formatCurrency(r.cost_price) },
                  { key: 'stock_value', header: 'Value', align: 'right', render: (r) => formatCurrency(r.stock_value) },
                ]}
                data={data.items || []}
              />
              <Pagination page={data.pagination?.page || 1} totalPages={data.pagination?.total_pages || 1} onPageChange={setPage} />
              {(data.variant_items || []).length > 0 && (
                <Card>
                  <CardHeader>
                    <CardTitle>Variant Stock Breakdown (Size &amp; Colour)</CardTitle>
                  </CardHeader>
                  <CardContent className="p-0">
                    <Table
                      className="rounded-none border-0"
                      columns={[
                        { key: 'product_name', header: 'Product' },
                        { key: 'size', header: 'Size' },
                        {
                          key: 'colour',
                          header: 'Colour',
                          render: (v) => (
                            <span className="inline-flex items-center gap-1.5">
                              <span
                                className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                                style={{ backgroundColor: v.colour_hex || getColourHex(v.colour) }}
                              />
                              {v.colour}
                            </span>
                          ),
                        },
                        {
                          key: 'current_stock',
                          header: 'Stock',
                          align: 'right',
                          render: (v) => `${formatQuantity(v.current_stock)} ${v.unit_short_name}`,
                        },
                        {
                          key: 'stock_value',
                          header: 'Value',
                          align: 'right',
                          render: (v) => formatCurrency(v.stock_value),
                        },
                      ]}
                      data={data.variant_items}
                    />
                  </CardContent>
                </Card>
              )}
            </>
          )}

          {activeTab === 'profit-loss' && (
            <div className="grid gap-4 md:grid-cols-2">
              <Card>
                <CardHeader>
                  <div>
                    <CardTitle>Actual Revenue &amp; Expenses (Ex-GST)</CardTitle>
                    <CardDescription>Derived directly from finalized invoices, returns, and expenses</CardDescription>
                  </div>
                </CardHeader>
                <CardContent className="space-y-2 text-sm">
                  <div className="flex justify-between"><span>Sales Revenue</span><strong>{formatCurrency(data.actual?.sales_revenue_ex_gst)}</strong></div>
                  <div className="flex justify-between"><span>Sales Returns</span><strong className="text-rose-600">-{formatCurrency(data.actual?.sales_returns_ex_gst)}</strong></div>
                  <div className="flex justify-between border-t border-[var(--border-color)] pt-2"><span>Net Sales Revenue</span><strong>{formatCurrency(data.actual?.net_sales_revenue)}</strong></div>
                  <div className="flex justify-between"><span>Operating Expenses</span><strong>{formatCurrency(data.actual?.operating_expenses)}</strong></div>
                </CardContent>
              </Card>

              <Card>
                <CardHeader>
                  <div>
                    <CardTitle>Estimated Profit &amp; Loss</CardTitle>
                    <CardDescription>Uses current product cost_price</CardDescription>
                  </div>
                  <Badge variant="warning">Estimate</Badge>
                </CardHeader>
                <CardContent className="space-y-2 text-sm">
                  <div className="flex justify-between"><span>Estimated COGS</span><strong>{formatCurrency(data.estimated?.estimated_cogs)}</strong></div>
                  <div className="flex justify-between"><span>Estimated Gross Profit</span><strong>{formatCurrency(data.estimated?.estimated_gross_profit)}</strong></div>
                  <div className="flex justify-between border-t border-[var(--border-color)] pt-2"><span>Estimated Net Profit</span><strong>{formatCurrency(data.estimated?.estimated_net_profit)}</strong></div>
                  <p className="pt-2 text-xs text-[var(--text-muted)]">{data.estimated?.limitation_note}</p>
                </CardContent>
              </Card>
            </div>
          )}

          {activeTab === 'gst' && (
            <>
              <div className="grid gap-4 sm:grid-cols-3">
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Net Output GST</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.output_gst?.net_total_gst)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Net Input GST (Purchases)</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.input_gst?.net_total_gst)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Net GST Difference</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.net_gst_payable_estimate)}</p></CardContent></Card>
              </div>
              <Table
                emptyMessage="No sales tax records in this range."
                columns={[
                  { key: 'tax_type', header: 'Tax Type' },
                  { key: 'taxable_amount', header: 'Taxable', align: 'right', render: (r) => formatCurrency(r.taxable_amount) },
                  { key: 'cgst_amount', header: 'CGST', align: 'right', render: (r) => formatCurrency(r.cgst_amount) },
                  { key: 'sgst_amount', header: 'SGST', align: 'right', render: (r) => formatCurrency(r.sgst_amount) },
                  { key: 'igst_amount', header: 'IGST', align: 'right', render: (r) => formatCurrency(r.igst_amount) },
                  { key: 'total_amount', header: 'Total', align: 'right', render: (r) => formatCurrency(r.total_amount) },
                ]}
                data={data.sales_by_tax_type || []}
              />
            </>
          )}

          {activeTab === 'customer-outstanding' && (
            <>
              <div className="grid gap-4 sm:grid-cols-2">
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Open Invoices</p><p className="mt-1 text-xl font-semibold">{data.summary?.open_invoices ?? 0}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Total Receivables</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.total_receivables)}</p></CardContent></Card>
              </div>
              <Table
                emptyMessage="No outstanding customer invoices."
                columns={[
                  { key: 'invoice_number', header: 'Invoice #' },
                  { key: 'customer_name', header: 'Customer' },
                  { key: 'invoice_date', header: 'Date', render: (r) => formatDate(r.invoice_date) },
                  { key: 'total_amount', header: 'Total', align: 'right', render: (r) => formatCurrency(r.total_amount) },
                  { key: 'paid_amount', header: 'Paid', align: 'right', render: (r) => formatCurrency(r.paid_amount) },
                  { key: 'returned_amount', header: 'Returned', align: 'right', render: (r) => formatCurrency(r.returned_amount) },
                  { key: 'outstanding_amount', header: 'Outstanding', align: 'right', render: (r) => <strong>{formatCurrency(r.outstanding_amount)}</strong> },
                ]}
                data={data.items || []}
              />
              <Pagination page={data.pagination?.page || 1} totalPages={data.pagination?.total_pages || 1} onPageChange={setPage} />
              {(data.variant_items || []).length > 0 && (
                <Card>
                  <CardHeader>
                    <CardTitle>Variant Stock Breakdown (Size &amp; Colour)</CardTitle>
                  </CardHeader>
                  <CardContent className="p-0">
                    <Table
                      className="rounded-none border-0"
                      columns={[
                        { key: 'product_name', header: 'Product' },
                        { key: 'size', header: 'Size' },
                        {
                          key: 'colour',
                          header: 'Colour',
                          render: (v) => (
                            <span className="inline-flex items-center gap-1.5">
                              <span
                                className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                                style={{ backgroundColor: v.colour_hex || getColourHex(v.colour) }}
                              />
                              {v.colour}
                            </span>
                          ),
                        },
                        {
                          key: 'current_stock',
                          header: 'Stock',
                          align: 'right',
                          render: (v) => `${formatQuantity(v.current_stock)} ${v.unit_short_name}`,
                        },
                        {
                          key: 'stock_value',
                          header: 'Value',
                          align: 'right',
                          render: (v) => formatCurrency(v.stock_value),
                        },
                      ]}
                      data={data.variant_items}
                    />
                  </CardContent>
                </Card>
              )}
            </>
          )}

          {activeTab === 'supplier-outstanding' && (
            <>
              <div className="grid gap-4 sm:grid-cols-2">
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Open Purchases</p><p className="mt-1 text-xl font-semibold">{data.summary?.open_purchases ?? 0}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Total Payables</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.total_payables)}</p></CardContent></Card>
              </div>
              <Table
                emptyMessage="No outstanding supplier purchases."
                columns={[
                  { key: 'purchase_number', header: 'Purchase #' },
                  { key: 'supplier_name', header: 'Supplier' },
                  { key: 'purchase_date', header: 'Date', render: (r) => formatDate(r.purchase_date) },
                  { key: 'total_amount', header: 'Total', align: 'right', render: (r) => formatCurrency(r.total_amount) },
                  { key: 'paid_amount', header: 'Paid', align: 'right', render: (r) => formatCurrency(r.paid_amount) },
                  { key: 'returned_amount', header: 'Returned', align: 'right', render: (r) => formatCurrency(r.returned_amount) },
                  { key: 'outstanding_amount', header: 'Outstanding', align: 'right', render: (r) => <strong>{formatCurrency(r.outstanding_amount)}</strong> },
                ]}
                data={data.items || []}
              />
              <Pagination page={data.pagination?.page || 1} totalPages={data.pagination?.total_pages || 1} onPageChange={setPage} />
              {(data.variant_items || []).length > 0 && (
                <Card>
                  <CardHeader>
                    <CardTitle>Variant Stock Breakdown (Size &amp; Colour)</CardTitle>
                  </CardHeader>
                  <CardContent className="p-0">
                    <Table
                      className="rounded-none border-0"
                      columns={[
                        { key: 'product_name', header: 'Product' },
                        { key: 'size', header: 'Size' },
                        {
                          key: 'colour',
                          header: 'Colour',
                          render: (v) => (
                            <span className="inline-flex items-center gap-1.5">
                              <span
                                className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                                style={{ backgroundColor: v.colour_hex || getColourHex(v.colour) }}
                              />
                              {v.colour}
                            </span>
                          ),
                        },
                        {
                          key: 'current_stock',
                          header: 'Stock',
                          align: 'right',
                          render: (v) => `${formatQuantity(v.current_stock)} ${v.unit_short_name}`,
                        },
                        {
                          key: 'stock_value',
                          header: 'Value',
                          align: 'right',
                          render: (v) => formatCurrency(v.stock_value),
                        },
                      ]}
                      data={data.variant_items}
                    />
                  </CardContent>
                </Card>
              )}
            </>
          )}

          {activeTab === 'expenses' && (
            <>
              <div className="grid gap-4 sm:grid-cols-3">
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Expense Entries</p><p className="mt-1 text-xl font-semibold">{data.summary?.expense_count ?? 0}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">GST Amount</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.gst_amount)}</p></CardContent></Card>
                <Card><CardContent><p className="text-xs text-[var(--text-muted)]">Total Expenses</p><p className="mt-1 text-xl font-semibold">{formatCurrency(data.summary?.total_amount)}</p></CardContent></Card>
              </div>
              <Table
                emptyMessage="No expenses in this range."
                columns={[
                  { key: 'category_name', header: 'Category' },
                  { key: 'expense_count', header: 'Count', align: 'right' },
                  { key: 'total_amount', header: 'Total', align: 'right', render: (r) => formatCurrency(r.total_amount) },
                ]}
                data={data.by_category || []}
              />
            </>
          )}
        </div>
      ) : null}
    </div>
  );
}
