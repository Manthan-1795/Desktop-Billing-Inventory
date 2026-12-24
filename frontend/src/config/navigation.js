import {
  BarChart3,
  Boxes,
  CreditCard,
  FileText,
  FolderTree,
  LayoutDashboard,
  Package,
  Receipt,
  RotateCcw,
  Settings,
  ShoppingBag,
  Truck,
  Users,
  Wallet,
} from 'lucide-react';

export const NAV_GROUPS = [
  {
    label: 'Overview',
    items: [
      { path: '/', label: 'Dashboard', icon: LayoutDashboard, description: 'Business overview and key metrics' },
    ],
  },
  {
    label: 'Catalog & Stock',
    items: [
      { path: '/products', label: 'Products', icon: Package, description: 'Manage product catalog, pricing, and stock' },
      { path: '/categories', label: 'Categories', icon: FolderTree, description: 'Organize products into categories' },
      { path: '/inventory', label: 'Inventory', icon: Boxes, description: 'Stock levels, adjustments, and movements' },
    ],
  },
  {
    label: 'Transactions',
    items: [
      { path: '/billing', label: 'Billing / Sales', icon: Receipt, description: 'Point-of-sale billing and invoice creation' },
      { path: '/invoices', label: 'Invoices', icon: FileText, description: 'Sales invoice history, printing, and status' },
      { path: '/purchases', label: 'Purchases', icon: ShoppingBag, description: 'Supplier purchase bills and stock intake' },
      { path: '/returns', label: 'Returns', icon: RotateCcw, description: 'Sales and purchase return management' },
    ],
  },
  {
    label: 'Parties & Finance',
    items: [
      { path: '/customers', label: 'Customers', icon: Users, description: 'Customer profiles and receivable balances' },
      { path: '/suppliers', label: 'Suppliers', icon: Truck, description: 'Supplier profiles and payable balances' },
      { path: '/payments', label: 'Payments', icon: CreditCard, description: 'Customer and supplier payment tracking' },
      { path: '/expenses', label: 'Expenses', icon: Wallet, description: 'Operational expense categories and entries' },
    ],
  },
  {
    label: 'Insights & System',
    items: [
      { path: '/reports', label: 'Reports', icon: BarChart3, description: 'Sales, GST, stock, and profit analytics' },
      { path: '/settings', label: 'Settings', icon: Settings, description: 'Company profile, invoice config, and backups' },
    ],
  },
];

export const ALL_NAV_ITEMS = NAV_GROUPS.flatMap((group) =>
  group.items.map((item) => ({ ...item, group: group.label }))
);
