import { useCallback, useEffect, useRef, useState } from 'react';
import {
  AlertTriangle,
  Archive,
  CheckCircle2,
  Database,
  Download,
  HardDriveUpload,
  Lock,
  LogOut,
  Plus,
  ShieldCheck,
  Trash2,
} from 'lucide-react';
import {
  Badge,
  Button,
  Card,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
  Checkbox,
  clearProductImageCache,
  ConfirmDialog,
  ErrorState,
  IconButton,
  Input,
  LoadingSpinner,
  Modal,
  PageHeader,
  Select,
  Table,
  Tabs,
  Textarea,
} from '../components/ui';
import {
  createManualBackup,
  deleteBackupFile,
  downloadBackupFile,
  downloadPortableBackupBundle,
  fetchApplicationSettings,
  fetchAuthStatus,
  fetchBackupHistory,
  fetchCompanySettings,
  fetchInvoiceSettings,
  getCompanyLogoUrl,
  inspectUploadedBackup,
  loginUser,
  logoutUser,
  restoreFromBackup,
  restoreFromUploadedBackup,
  setupInitialAdmin,
  updateApplicationSettings,
  updateCompanySettings,
  updateInvoiceSettings,
  uploadCompanyLogo,
} from '../services/settingsService';
import { normalizeApiError } from '../services/api';
import { useAuthStore } from '../stores/authStore';
import { useSettingsStore } from '../stores/settingsStore';
import { useUiStore } from '../stores/uiStore';
import { useToastStore } from '../stores/toastStore';
import { formatDateTime } from '../utils/formatters';

function hasImageWarnings(report) {
  return Boolean(report?.missing || report?.unmatched);
}

function imageSummary(report) {
  if (!report) return '';
  return [
    `${report.products} products`,
    `${report.images} image files`,
    `${report.linked} linked products`,
    report.relinked > 0 && `${report.relinked} links recovered`,
    `${report.missing} missing files`,
    `${report.unmatched} unmatched images`,
  ].filter(Boolean).join(' · ');
}

function ImageReport({ report, title }) {
  if (!report) return null;
  const warning = hasImageWarnings(report);
  return (
    <div role="status" className={`rounded-lg border px-4 py-3 text-sm ${warning
      ? 'border-amber-300 bg-amber-50 text-amber-950 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200'
      : 'border-[var(--border-color)] bg-[var(--bg-subtle)] text-[var(--text-primary)]'}`}>
      <div className="flex items-center gap-2 font-semibold">
        {warning ? <AlertTriangle className="h-4 w-4" /> : <CheckCircle2 className="h-4 w-4" />}
        {title}
      </div>
      <p className="mt-1 text-xs">{imageSummary(report)}</p>
      {report.missing > 0 && (
        <p className="mt-1 text-xs">
          Missing images for product IDs {report.missing_product_ids.join(', ')}
          {report.missing > report.missing_product_ids.length ? ' and others' : ''}.
          {' '}Check the matching assets ZIP or upload the originals in Products.
        </p>
      )}
      {report.unmatched > 0 && (
        <p className="mt-1 text-xs">Unmatched images have no product link. Restore reconnects only verified matches.</p>
      )}
    </div>
  );
}

export default function SettingsPage() {
  const [tab, setTab] = useState('company');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const token = useAuthStore((s) => s.token);
  const user = useAuthStore((s) => s.user);
  const needsSetup = useAuthStore((s) => s.needsSetup);
  const setAuthState = useAuthStore((s) => s.setAuthState);
  const clearAuth = useAuthStore((s) => s.clearAuth);

  const theme = useUiStore((s) => s.theme);
  const setTheme = useUiStore((s) => s.setTheme);
  const addToast = useToastStore((s) => s.addToast);

  // Auth forms
  const [authForm, setAuthForm] = useState({
    full_name: '',
    username: '',
    email: '',
    password: '',
  });
  const [authError, setAuthError] = useState('');
  const [authBusy, setAuthBusy] = useState(false);

  const setBusinessProfile = useSettingsStore((s) => s.setBusinessProfile);
  const bumpLogoVersion = useSettingsStore((s) => s.bumpLogoVersion);

  // Settings forms
  const [company, setCompany] = useState({
    company_name: '',
    tagline: '',
    invoice_header_name: '',
    barcode_footer_text: 'SIMRAN COLLECTION',
    authorized_signatory_label: 'Authorized Signatory',
    show_barcode_footer: true,
    show_invoice_logo: true,
    show_business_address: true,
    show_contact_details: true,
    show_gstin: true,
    show_tagline: true,
    legal_name: '',
    gstin: '',
    pan: '',
    state_name: '',
    state_code: '',
    phone: '',
    email: '',
    website: '',
    address_line1: '',
    address_line2: '',
    city: '',
    pincode: '',
    country: 'India',
    has_logo: false,
  });
  const [logoVer, setLogoVer] = useState(0);

  const [invoiceCfg, setInvoiceCfg] = useState({
    invoice_prefix: 'INV-',
    purchase_prefix: 'PUR-',
    sales_return_prefix: 'SRN-',
    purchase_return_prefix: 'PRN-',
    number_padding: 5,
    default_tax_inclusive: false,
    default_payment_terms: '',
    terms_and_conditions: '',
    footer_note: '',
    bank_name: '',
    bank_account_number: '',
    bank_ifsc: '',
    upi_id: '',
  });

  const [appPrefs, setAppPrefs] = useState({
    currency_code: 'INR',
    currency_symbol: '₹',
    date_format: 'DD/MM/YYYY',
    default_page_size: 15,
    low_stock_alert_enabled: true,
    whatsapp_enabled: true,
    whatsapp_auto_popup: false,
    whatsapp_country_code: '91',
    whatsapp_template: '',
  });

  const [backups, setBackups] = useState([]);
  const [backupResult, setBackupResult] = useState(null);
  const inspectionId = useRef(0);
  const [saving, setSaving] = useState(false);
  const [restoreTarget, setRestoreTarget] = useState(null);
  const [deleteTarget, setDeleteTarget] = useState(null);

  const [importOpen, setImportOpen] = useState(false);
  const [importFile, setImportFile] = useState(null);
  const [importAssetsFile, setImportAssetsFile] = useState(null);
  const [inspecting, setInspecting] = useState(false);
  const [inspectInfo, setInspectInfo] = useState(null);
  const [inspectError, setInspectError] = useState('');
  const [importConfirmed, setImportConfirmed] = useState(false);
  const [importing, setImporting] = useState(false);

  const loadAll = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const status = await fetchAuthStatus();
      setAuthState({
        token: status.authenticated ? token : null,
        user: status.user,
        needsSetup: status.needs_setup,
      });

      if (status.authenticated && status.user?.role === 'admin') {
        const [comp, inv, app, hist] = await Promise.all([
          fetchCompanySettings(),
          fetchInvoiceSettings(),
          fetchApplicationSettings(),
          fetchBackupHistory(),
        ]);
        setCompany((prev) => ({ ...prev, ...comp }));
        setInvoiceCfg((prev) => ({
          ...prev,
          ...inv,
          default_tax_inclusive: Boolean(inv.default_tax_inclusive),
        }));
        setAppPrefs((prev) => ({ ...prev, ...app }));
        setBackups(hist);
      }
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [token, setAuthState]);

  useEffect(() => {
    loadAll();
  }, [loadAll]);

  const handleSetupAdmin = async (e) => {
    e.preventDefault();
    setAuthBusy(true);
    setAuthError('');
    try {
      const session = await setupInitialAdmin({
        full_name: authForm.full_name,
        username: authForm.username,
        email: authForm.email || null,
        password: authForm.password,
      });
      setAuthState({ token: session.token, user: session.user, needsSetup: false });
      addToast({ title: 'Administrator account created', variant: 'success' });
    } catch (err) {
      setAuthError(normalizeApiError(err).message);
    } finally {
      setAuthBusy(false);
    }
  };

  const handleLogin = async (e) => {
    e.preventDefault();
    setAuthBusy(true);
    setAuthError('');
    try {
      const session = await loginUser({
        username: authForm.username,
        password: authForm.password,
      });
      setAuthState({ token: session.token, user: session.user, needsSetup: false });
      addToast({ title: 'Signed in', variant: 'success' });
    } catch (err) {
      setAuthError(normalizeApiError(err).message);
    } finally {
      setAuthBusy(false);
    }
  };

  const handleLogout = async () => {
    try {
      await logoutUser();
    } catch {
      // Ignore
    }
    clearAuth();
    addToast({ title: 'Signed out', variant: 'info' });
  };

  const handleSaveCompany = async (e) => {
    e.preventDefault();
    setSaving(true);
    try {
      const saved = await updateCompanySettings(company);
      setCompany((prev) => ({ ...prev, ...saved }));
      setBusinessProfile(saved);
      addToast({ title: 'Company profile saved', variant: 'success' });
    } catch (err) {
      addToast({ title: 'Save failed', description: normalizeApiError(err).message, variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  const handleLogoUpload = async (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    try {
      await uploadCompanyLogo(file);
      setCompany((prev) => ({ ...prev, has_logo: true }));
      setLogoVer((v) => v + 1);
      bumpLogoVersion();
      addToast({ title: 'Company logo uploaded', variant: 'success' });
    } catch (err) {
      addToast({ title: 'Upload failed', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const handleSaveInvoice = async (e) => {
    e.preventDefault();
    setSaving(true);
    try {
      const saved = await updateInvoiceSettings(invoiceCfg);
      setInvoiceCfg((prev) => ({
        ...prev,
        ...saved,
        default_tax_inclusive: Boolean(saved.default_tax_inclusive),
      }));
      addToast({ title: 'Invoice settings saved', variant: 'success' });
    } catch (err) {
      addToast({ title: 'Save failed', description: normalizeApiError(err).message, variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  const handleSaveAppPrefs = async (e) => {
    e.preventDefault();
    setSaving(true);
    try {
      const saved = await updateApplicationSettings(appPrefs);
      setAppPrefs(saved);
      addToast({ title: 'Application preferences saved', variant: 'success' });
    } catch (err) {
      addToast({ title: 'Save failed', description: normalizeApiError(err).message, variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  const showBackupResult = (result, title) => {
    const report = result.image_report;
    const warning = hasImageWarnings(report);
    setBackupResult({ report, title });
    addToast({
      title: warning ? `${title} with image warnings` : title,
      description: result.pre_restore_backup
        ? `Safety backup saved as ${result.pre_restore_backup}`
        : imageSummary(report),
      variant: warning ? 'warning' : 'success',
    });
  };

  const handleCreateBackup = async () => {
    setSaving(true);
    try {
      showBackupResult(await createManualBackup(), 'Backup created');
      setBackups(await fetchBackupHistory());
    } catch (err) {
      addToast({ title: 'Backup failed', description: normalizeApiError(err).message, variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  const handleRestore = async () => {
    if (!restoreTarget) return;
    setSaving(true);
    try {
      const res = await restoreFromBackup(restoreTarget.id);
      clearProductImageCache();
      showBackupResult(res, 'Backup restored');
      setRestoreTarget(null);
      setBackups(await fetchBackupHistory());
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      addToast({ title: 'Restore failed', description: normalizeApiError(err).message, variant: 'error' });
      setRestoreTarget(null);
    } finally {
      setSaving(false);
    }
  };

  const openImportRestoreModal = () => {
    inspectionId.current++;
    setInspecting(false);
    setImportFile(null);
    setImportAssetsFile(null);
    setInspectInfo(null);
    setInspectError('');
    setImportConfirmed(false);
    setImportOpen(true);
  };

  const runInspect = async (bFile, aFile) => {
    const current = ++inspectionId.current;
    setImportConfirmed(false);
    if (!bFile) {
      setInspecting(false);
      setInspectInfo(null);
      setInspectError('');
      return;
    }
    setInspecting(true);
    setInspectInfo(null);
    setInspectError('');
    try {
      const info = await inspectUploadedBackup(bFile, aFile);
      if (current === inspectionId.current) setInspectInfo(info);
    } catch (err) {
      if (current === inspectionId.current) setInspectError(normalizeApiError(err).message);
    } finally {
      if (current === inspectionId.current) setInspecting(false);
    }
  };

  const handleImportRestore = async () => {
    if (!importFile || !inspectInfo || !importConfirmed) return;
    setImporting(true);
    try {
      const res = await restoreFromUploadedBackup(importFile, importAssetsFile);
      clearProductImageCache();
      showBackupResult(res, 'Backup restored');
      setImportOpen(false);
      await loadAll();
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      addToast({
        title: 'Restore failed',
        description: normalizeApiError(err).message,
        variant: 'error',
      });
    } finally {
      setImporting(false);
    }
  };

  const handleDeleteBackup = async () => {
    if (!deleteTarget) return;
    setSaving(true);
    try {
      await deleteBackupFile(deleteTarget.id);
      addToast({ title: 'Backup deleted', variant: 'info' });
      setDeleteTarget(null);
      setBackups(await fetchBackupHistory());
    } catch (err) {
      addToast({ title: 'Delete failed', description: normalizeApiError(err).message, variant: 'error' });
      setDeleteTarget(null);
    } finally {
      setSaving(false);
    }
  };

  if (loading) {
    return (
      <div className="py-12 text-center">
        <LoadingSpinner label="Loading settings..." />
      </div>
    );
  }

  if (error) {
    return <ErrorState description={error} onRetry={loadAll} />;
  }

  if (!user) {
    return (
      <div className="mx-auto max-w-md space-y-6 py-6">
        <PageHeader
          title={needsSetup ? 'First-Run Administrator Setup' : 'Administrator Sign In'}
          description={
            needsSetup
              ? 'Create the local administrator account to protect settings and database backups.'
              : 'Sign in with your administrator credentials to manage settings and backups.'
          }
        />

        <Card>
          <CardContent>
            <form
              onSubmit={needsSetup ? handleSetupAdmin : handleLogin}
              className="space-y-4"
            >
              {authError && (
                <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
                  {authError}
                </p>
              )}
              {needsSetup && (
                <>
                  <Input
                    label="Full Name"
                    required
                    value={authForm.full_name}
                    onChange={(e) => setAuthForm((f) => ({ ...f, full_name: e.target.value }))}
                  />
                  <Input
                    label="Email (Optional)"
                    type="email"
                    value={authForm.email}
                    onChange={(e) => setAuthForm((f) => ({ ...f, email: e.target.value }))}
                  />
                </>
              )}
              <Input
                label={needsSetup ? 'Username' : 'Username or Email'}
                required
                value={authForm.username}
                onChange={(e) => setAuthForm((f) => ({ ...f, username: e.target.value }))}
              />
              <Input
                label="Password"
                type="password"
                required
                hint={needsSetup ? 'Minimum 8 characters' : undefined}
                value={authForm.password}
                onChange={(e) => setAuthForm((f) => ({ ...f, password: e.target.value }))}
              />
              <Button type="submit" className="w-full" loading={authBusy}>
                <Lock className="h-4 w-4" />
                {needsSetup ? 'Create Administrator Account' : 'Sign In'}
              </Button>
            </form>
          </CardContent>
        </Card>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Settings & Backup"
        description="Configure company profile, invoice numbering, preferences, security, and offline backups."
        actions={
          <Button variant="outline" size="md" onClick={handleLogout}>
            <LogOut className="h-4 w-4" />
            Sign Out ({user.username})
          </Button>
        }
      />

      <Tabs
        activeTab={tab}
        onChange={setTab}
        tabs={[
          { id: 'company', label: 'Company Profile' },
          { id: 'invoice', label: 'Invoice Settings' },
          { id: 'application', label: 'Preferences' },
          { id: 'backup', label: 'Backup & Restore' },
          { id: 'security', label: 'Account' },
        ]}
      />

      {tab === 'company' && (
        <Card>
          <CardHeader>
            <div>
              <CardTitle>Company Profile</CardTitle>
              <CardDescription>Displayed on PDF invoices and tax reports</CardDescription>
            </div>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSaveCompany} className="space-y-4">
              <div className="flex items-center gap-4 rounded-lg border border-[var(--border-color)] p-3">
                {company.has_logo ? (
                  <img
                    key={logoVer}
                    src={getCompanyLogoUrl()}
                    alt="Company Logo"
                    className="h-12 w-auto rounded border border-[var(--border-color)] object-contain"
                  />
                ) : (
                  <div className="flex h-12 w-12 items-center justify-center rounded bg-[var(--bg-subtle)] text-xs text-[var(--text-muted)]">
                    No Logo
                  </div>
                )}
                <div>
                  <label className="text-xs font-medium text-[var(--text-primary)]">
                    Upload Logo (PNG, JPEG, WebP, max 2 MB)
                  </label>
                  <input
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    onChange={handleLogoUpload}
                    className="mt-1 block text-xs text-[var(--text-muted)]"
                  />
                </div>
              </div>

              <div className="grid gap-4 sm:grid-cols-2">
                <Input label="Business / Shop Name" required value={company.company_name || ''} onChange={(e) => setCompany((c) => ({ ...c, company_name: e.target.value }))} />
                <Input label="Tagline (Optional)" placeholder="e.g. Ethnic & Designer Wear" value={company.tagline || ''} onChange={(e) => setCompany((c) => ({ ...c, tagline: e.target.value }))} />
                <Input label="Legal Name" value={company.legal_name || ''} onChange={(e) => setCompany((c) => ({ ...c, legal_name: e.target.value }))} />
                <Input label="GSTIN" value={company.gstin || ''} onChange={(e) => setCompany((c) => ({ ...c, gstin: e.target.value }))} />
                <Input label="PAN" value={company.pan || ''} onChange={(e) => setCompany((c) => ({ ...c, pan: e.target.value }))} />
                <Input label="State Name" value={company.state_name || ''} onChange={(e) => setCompany((c) => ({ ...c, state_name: e.target.value }))} />
                <Input label="State Code (2 digits)" value={company.state_code || ''} onChange={(e) => setCompany((c) => ({ ...c, state_code: e.target.value }))} />
                <Input label="Phone" value={company.phone || ''} onChange={(e) => setCompany((c) => ({ ...c, phone: e.target.value }))} />
                <Input label="Email" type="email" value={company.email || ''} onChange={(e) => setCompany((c) => ({ ...c, email: e.target.value }))} />
                <Input label="Website" value={company.website || ''} onChange={(e) => setCompany((c) => ({ ...c, website: e.target.value }))} />
                <Input label="Address Line 1" value={company.address_line1 || ''} onChange={(e) => setCompany((c) => ({ ...c, address_line1: e.target.value }))} />
                <Input label="Address Line 2" value={company.address_line2 || ''} onChange={(e) => setCompany((c) => ({ ...c, address_line2: e.target.value }))} />
                <Input label="City" value={company.city || ''} onChange={(e) => setCompany((c) => ({ ...c, city: e.target.value }))} />
                <Input label="PIN Code" value={company.pincode || ''} onChange={(e) => setCompany((c) => ({ ...c, pincode: e.target.value }))} />
                <Input label="Country" value={company.country || 'India'} onChange={(e) => setCompany((c) => ({ ...c, country: e.target.value }))} />
              </div>

              <div className="rounded-lg border border-[var(--border-subtle)] bg-[var(--bg-subtle)]/50 p-4 space-y-3">
                <div>
                  <h4 className="text-sm font-semibold text-[var(--text-primary)]">Document &amp; Barcode Customization</h4>
                  <p className="text-xs text-[var(--text-muted)]">Control how your business details appear on invoices and A4 Barcode Labels.</p>
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                  <Input
                    label="Invoice Header Name (Optional)"
                    placeholder="Defaults to Business / Shop Name"
                    value={company.invoice_header_name || ''}
                    onChange={(e) => setCompany((c) => ({ ...c, invoice_header_name: e.target.value }))}
                  />
                  <Input
                    label="Barcode Label Footer Text"
                    placeholder="SIMRAN COLLECTION"
                    value={company.barcode_footer_text ?? ''}
                    onChange={(e) => setCompany((c) => ({ ...c, barcode_footer_text: e.target.value }))}
                  />
                  <Input
                    label="Authorized Signatory Label"
                    placeholder="Authorized Signatory"
                    value={company.authorized_signatory_label ?? ''}
                    onChange={(e) => setCompany((c) => ({ ...c, authorized_signatory_label: e.target.value }))}
                  />
                </div>
                <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3 pt-1">
                  <Checkbox
                    label="Show Business Name on Barcode Labels"
                    checked={company.show_barcode_footer !== false}
                    onChange={(e) => setCompany((c) => ({ ...c, show_barcode_footer: e.target.checked }))}
                  />
                  <Checkbox
                    label="Show Logo on Invoices"
                    checked={company.show_invoice_logo !== false}
                    onChange={(e) => setCompany((c) => ({ ...c, show_invoice_logo: e.target.checked }))}
                  />
                  <Checkbox
                    label="Show Tagline on Invoices"
                    checked={company.show_tagline !== false}
                    onChange={(e) => setCompany((c) => ({ ...c, show_tagline: e.target.checked }))}
                  />
                  <Checkbox
                    label="Show Address on Invoices"
                    checked={company.show_business_address !== false}
                    onChange={(e) => setCompany((c) => ({ ...c, show_business_address: e.target.checked }))}
                  />
                  <Checkbox
                    label="Show Contact Details on Invoices"
                    checked={company.show_contact_details !== false}
                    onChange={(e) => setCompany((c) => ({ ...c, show_contact_details: e.target.checked }))}
                  />
                </div>
              </div>

              <div className="flex justify-end">
                <Button type="submit" loading={saving}>Save Company Profile</Button>
              </div>
            </form>
          </CardContent>
        </Card>
      )}

      {tab === 'invoice' && (
        <Card>
          <CardHeader>
            <div>
              <CardTitle>Invoice &amp; Document Configuration</CardTitle>
              <CardDescription>Counters are preserved automatically to prevent duplicate numbers</CardDescription>
            </div>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSaveInvoice} className="space-y-4">
              <div className="grid gap-4 sm:grid-cols-3">
                <Input label="Invoice Prefix" required value={invoiceCfg.invoice_prefix || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, invoice_prefix: e.target.value }))} />
                <Input label="Purchase Prefix" required value={invoiceCfg.purchase_prefix || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, purchase_prefix: e.target.value }))} />
                <Input label="Number Padding" type="number" min={2} max={10} required value={invoiceCfg.number_padding || 5} onChange={(e) => setInvoiceCfg((s) => ({ ...s, number_padding: e.target.value }))} />
                <Input label="Sales Return Prefix" required value={invoiceCfg.sales_return_prefix || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, sales_return_prefix: e.target.value }))} />
                <Input label="Purchase Return Prefix" required value={invoiceCfg.purchase_return_prefix || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, purchase_return_prefix: e.target.value }))} />
                <Input label="Default Payment Terms" value={invoiceCfg.default_payment_terms || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, default_payment_terms: e.target.value }))} />
                <Input label="Bank Name" value={invoiceCfg.bank_name || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, bank_name: e.target.value }))} />
                <Input label="Account Number" value={invoiceCfg.bank_account_number || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, bank_account_number: e.target.value }))} />
                <Input label="IFSC Code" value={invoiceCfg.bank_ifsc || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, bank_ifsc: e.target.value }))} />
                <Input label="UPI ID" value={invoiceCfg.upi_id || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, upi_id: e.target.value }))} />
                <Input label="Footer Note" value={invoiceCfg.footer_note || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, footer_note: e.target.value }))} />
              </div>
              <Textarea label="Terms & Conditions" rows={3} value={invoiceCfg.terms_and_conditions || ''} onChange={(e) => setInvoiceCfg((s) => ({ ...s, terms_and_conditions: e.target.value }))} />
              <div className="flex justify-end">
                <Button type="submit" loading={saving}>Save Invoice Settings</Button>
              </div>
            </form>
          </CardContent>
        </Card>
      )}

      {tab === 'application' && (
        <Card>
          <CardHeader>
            <CardTitle>Application Preferences</CardTitle>
          </CardHeader>
          <CardContent>
            <form onSubmit={handleSaveAppPrefs} className="space-y-4">
              <div className="grid gap-4 sm:grid-cols-2">
                <Select
                  label="Theme"
                  value={theme}
                  onChange={(e) => setTheme(e.target.value)}
                  options={[
                    { value: 'light', label: 'Light Mode' },
                    { value: 'dark', label: 'Dark Mode' },
                  ]}
                />
                <Select
                  label="Currency"
                  value={appPrefs.currency_code}
                  onChange={(e) => setAppPrefs((p) => ({ ...p, currency_code: e.target.value }))}
                  options={[
                    { value: 'INR', label: 'INR (₹)' },
                    { value: 'USD', label: 'USD ($)' },
                  ]}
                />
                <Select
                  label="Date Format"
                  value={appPrefs.date_format}
                  onChange={(e) => setAppPrefs((p) => ({ ...p, date_format: e.target.value }))}
                  options={[
                    { value: 'DD/MM/YYYY', label: 'DD/MM/YYYY (22/12/2026)' },
                  ]}
                />
                <Input
                  label="Default Table Page Size"
                  type="number"
                  min={10}
                  max={100}
                  value={appPrefs.default_page_size}
                  onChange={(e) => setAppPrefs((p) => ({ ...p, default_page_size: Number(e.target.value) }))}
                />
              </div>
              <Checkbox
                label="Enable Low-Stock Alerts"
                checked={Boolean(appPrefs.low_stock_alert_enabled)}
                onChange={(e) => setAppPrefs((p) => ({ ...p, low_stock_alert_enabled: e.target.checked }))}
              />
              <fieldset className="space-y-3 border-t border-[var(--border-color)] pt-4">
                <h4 className="font-semibold text-[var(--text-primary)]">WhatsApp invoice sharing</h4>
                <Checkbox
                  label="Enable Send on WhatsApp"
                  className="flex w-full"
                  checked={Boolean(appPrefs.whatsapp_enabled)}
                  onChange={(e) => setAppPrefs((p) => ({ ...p, whatsapp_enabled: e.target.checked }))}
                />
                <Checkbox
                    label="Open the sharing window after finalizing in Billing / Sales"
                  className="flex w-full"
                  disabled={!appPrefs.whatsapp_enabled}
                  checked={Boolean(appPrefs.whatsapp_auto_popup)}
                  onChange={(e) => setAppPrefs((p) => ({ ...p, whatsapp_auto_popup: e.target.checked }))}
                />
                <Input
                  label="Default country code (without +)"
                  wrapperClassName="max-w-xs"
                  required inputMode="numeric" pattern="[1-9][0-9]{0,2}" maxLength={3}
                  value={appPrefs.whatsapp_country_code}
                  onChange={(e) => setAppPrefs((p) => ({ ...p, whatsapp_country_code: e.target.value }))}
                />
                <Textarea
                  label="WhatsApp message template"
                  hint="Available fields — {customer}, {business}, {invoice}, {date}, {total}, {paid}, {balance}"
                  required maxLength={600} rows={6}
                  value={appPrefs.whatsapp_template}
                  onChange={(e) => setAppPrefs((p) => ({ ...p, whatsapp_template: e.target.value }))}
                />
              </fieldset>
              <div className="flex justify-end">
                <Button type="submit" loading={saving}>Save Preferences</Button>
              </div>
            </form>
          </CardContent>
        </Card>
      )}

      {tab === 'backup' && (
        <div className="space-y-4">
          {backupResult && <ImageReport {...backupResult} />}
          <Card>
            <CardHeader>
              <div>
                <CardTitle>Offline Database Backup &amp; Restore</CardTitle>
                <CardDescription>
                  Download the portable ZIP to keep images, documents and database records together. SQL alone contains no image files.
                </CardDescription>
              </div>
              <div className="flex flex-wrap items-center gap-2">
                <Button variant="outline" size="sm" onClick={openImportRestoreModal}>
                  <HardDriveUpload className="h-3.5 w-3.5" />
                  Restore Backup
                </Button>
                <Button size="sm" onClick={handleCreateBackup} loading={saving}>
                  <Plus className="h-3.5 w-3.5" />
                  Create Backup Now
                </Button>
              </div>
            </CardHeader>
            <CardContent className="p-0">
              <Table
                className="rounded-none border-0"
                emptyMessage="No database backups created yet."
                columns={[
                  { key: 'filename', header: 'Backup File' },
                  {
                    key: 'kind',
                    header: 'Type',
                    render: (r) => <Badge variant={r.kind === 'pre_restore' ? 'warning' : 'info'}>{r.kind}</Badge>,
                  },
                  {
                    key: 'size_bytes',
                    header: 'Size',
                    align: 'right',
                    render: (r) => `${(Number(r.size_bytes) / 1024).toFixed(1)} KB`,
                  },
                  {
                    key: 'status',
                    header: 'Integrity',
                    render: (r) => hasImageWarnings(r.image_report)
                      ? <span title={imageSummary(r.image_report)}><Badge variant="warning">Check images</Badge></span>
                      : <Badge variant={r.status === 'valid' ? 'success' : 'danger'}>{r.status}</Badge>,
                  },
                  {
                    key: 'created_at',
                    header: 'Created',
                    render: (r) => formatDateTime(r.created_at),
                  },
                  {
                    key: 'actions',
                    header: 'Actions',
                    align: 'right',
                    render: (r) => (
                      <div className="inline-flex items-center gap-1">
                        <IconButton
                          label="Download portable bundle (.zip)"
                          size="sm"
                          onClick={() =>
                            downloadPortableBackupBundle(r.id).catch((err) =>
                              addToast({
                                title: 'Bundle download failed',
                                description: normalizeApiError(err).message,
                                variant: 'error',
                              })
                            )
                          }
                        >
                          <Archive className="h-3.5 w-3.5 text-blue-600" />
                        </IconButton>
                        <IconButton
                          label="Download SQL only (no images)"
                          size="sm"
                          onClick={() =>
                            downloadBackupFile(r.id).catch((err) =>
                              addToast({
                                title: 'Download failed',
                                description: normalizeApiError(err).message,
                                variant: 'error',
                              })
                            )
                          }
                        >
                          <Download className="h-3.5 w-3.5" />
                        </IconButton>
                        <IconButton label="Restore backup" size="sm" onClick={() => setRestoreTarget(r)}>
                          <HardDriveUpload className="h-3.5 w-3.5 text-amber-600" />
                        </IconButton>
                        <IconButton label="Delete backup" size="sm" onClick={() => setDeleteTarget(r)}>
                          <Trash2 className="h-3.5 w-3.5 text-rose-500" />
                        </IconButton>
                      </div>
                    ),
                  },
                ]}
                data={backups}
              />
            </CardContent>
          </Card>
        </div>
      )}

      {tab === 'security' && (
        <Card>
          <CardHeader>
            <div>
              <CardTitle>Active Administrator Session</CardTitle>
              <CardDescription>Local role-based session stored in %APPDATA%</CardDescription>
            </div>
            <ShieldCheck className="h-5 w-5 text-emerald-600" />
          </CardHeader>
          <CardContent className="space-y-2 text-sm">
            <div><span className="text-[var(--text-muted)]">Full Name: </span><strong>{user.full_name}</strong></div>
            <div><span className="text-[var(--text-muted)]">Username: </span><strong>{user.username}</strong></div>
            <div><span className="text-[var(--text-muted)]">Role: </span><Badge variant="success">{user.role}</Badge></div>
          </CardContent>
        </Card>
      )}

      <ConfirmDialog
        open={Boolean(restoreTarget)}
        onClose={() => setRestoreTarget(null)}
        onConfirm={handleRestore}
        loading={saving}
        variant="danger"
        title="Restore Database Backup?"
        message={`Restoring "${restoreTarget?.filename}" replaces all current records. A safety backup will be created first. ${imageSummary(restoreTarget?.image_report)}`}
        confirmLabel="Yes, Restore Database"
      />

      <ConfirmDialog
        open={Boolean(deleteTarget)}
        onClose={() => setDeleteTarget(null)}
        onConfirm={handleDeleteBackup}
        loading={saving}
        variant="danger"
        title="Delete Backup"
        message={`Delete backup "${deleteTarget?.filename}"? This cannot be undone.`}
        confirmLabel="Delete"
      />

      {/* Restore Backup From Computer / USB Modal */}
      <Modal
        open={importOpen}
        onClose={() => {
          if (!importing) setImportOpen(false);
        }}
        title="Restore Backup"
        description="Select a portable .zip backup bundle or .sql backup file from this computer or USB drive."
        size="lg"
        footer={
          <>
            <Button
              variant="outline"
              size="sm"
              disabled={importing}
              onClick={() => setImportOpen(false)}
            >
              Cancel
            </Button>
            <Button
              variant="danger"
              size="sm"
              disabled={!inspectInfo || !importConfirmed || inspecting}
              loading={importing}
              onClick={handleImportRestore}
            >
              <HardDriveUpload className="h-3.5 w-3.5" />
              {importing ? 'Restoring Backup...' : 'Confirm & Restore Backup'}
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-1.5">
              <label className="block text-[13px] font-semibold text-[var(--text-primary)]/90">
                Backup File (.zip or .sql) <span className="text-rose-500">*</span>
              </label>
              <input
                type="file"
                accept=".zip,.sql"
                disabled={importing}
                onChange={(e) => {
                  const file = e.target.files?.[0] || null;
                  setImportFile(file);
                  setImportAssetsFile(null);
                  runInspect(file, null);
                }}
                className="block w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-3 py-1.5 text-xs text-[var(--text-primary)] file:mr-3 file:rounded-md file:border-0 file:bg-[var(--accent-soft)] file:px-2.5 file:py-1 file:text-xs file:font-medium file:text-[var(--accent-text)]"
              />
              <p className="text-[11px] text-[var(--text-muted)]">
                Portable <code>.zip</code> bundles include database, product images, documents, and logo.
              </p>
            </div>

            {importFile && importFile.name.toLowerCase().endsWith('.sql') && (
              <div className="space-y-1.5">
                <label className="block text-[13px] font-semibold text-[var(--text-primary)]/90">
                  Companion Assets Archive (.assets.zip, Optional)
                </label>
                <input
                  type="file"
                  accept=".zip"
                  key={importFile.name + importFile.lastModified}
                  disabled={importing}
                  onChange={(e) => {
                    const aFile = e.target.files?.[0] || null;
                    setImportAssetsFile(aFile);
                    runInspect(importFile, aFile);
                  }}
                  className="block w-full rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-3 py-1.5 text-xs text-[var(--text-primary)] file:mr-3 file:rounded-md file:border-0 file:bg-[var(--bg-subtle)] file:px-2.5 file:py-1 file:text-xs file:font-medium file:text-[var(--text-secondary)]"
                />
                <p className="text-[11px] text-[var(--text-muted)]">
                  Select the matching <code>.sql.assets.zip</code> if restoring from raw SQL files.
                </p>
              </div>
            )}
          </div>

          {inspecting && (
            <div className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/40 py-6 text-center">
              <LoadingSpinner label="Validating backup integrity and schema compatibility..." />
            </div>
          )}

          {inspectError && (
            <div className="flex items-start gap-2.5 rounded-lg border border-rose-300 bg-rose-50 px-3.5 py-3 text-xs text-rose-700 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-300">
              <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" />
              <div>
                <p className="font-semibold">Backup validation failed</p>
                <p className="mt-0.5">{inspectError}</p>
              </div>
            </div>
          )}

          {inspectInfo && (
            <div className="space-y-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/35 p-4 text-xs">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="inline-flex items-center gap-1.5 font-semibold text-emerald-700 dark:text-emerald-400">
                  <CheckCircle2 className="h-4 w-4" />
                  Database checksum and schema verified
                </span>
                <Badge variant={inspectInfo.authenticity === 'same_machine' ? 'success' : 'info'}>
                  {inspectInfo.authenticity === 'same_machine'
                    ? 'Same-Machine Verified'
                    : 'Cross-Computer Checksum Verified'}
                </Badge>
              </div>

              <div className="grid gap-3 sm:grid-cols-2 md:grid-cols-4">
                <div>
                  <span className="text-[var(--text-muted)]">Backup Date</span>
                  <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                    {inspectInfo.created_at ? formatDateTime(inspectInfo.created_at) : '—'}
                  </p>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Format / Version</span>
                  <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                    {inspectInfo.format === 'portable_zip' ? 'Portable ZIP' : 'SQL'} · v{inspectInfo.version}
                  </p>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Database Tables</span>
                  <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                    {inspectInfo.table_count} tables
                  </p>
                </div>
                <div>
                  <span className="text-[var(--text-muted)]">Included Assets</span>
                  <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                    {inspectInfo.assets?.products ?? 0} images · {inspectInfo.assets?.documents ?? 0} docs
                    {inspectInfo.assets?.logos > 0 ? ` · ${inspectInfo.assets.logos} logo` : ''}
                  </p>
                </div>
              </div>

              <ImageReport report={inspectInfo.image_report} title="Product images in this backup" />
              {inspectInfo.format === 'sql' && !importAssetsFile && (
                <p className="font-medium">SQL alone contains no images. Add the matching .sql.assets.zip file to restore photos.</p>
              )}
              <div className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200">
                <p className="font-semibold">Warning: Current application data will be replaced</p>
                <p className="mt-0.5">
                  Restoring replaces all current products, variants, stock, customers, suppliers, invoices,
                  purchases, expenses, and settings. An automatic pre-restore backup of your current system
                  will be created first for safety.
                </p>
              </div>

              <Checkbox
                label="I understand that current data will be replaced and want to proceed with restoring this backup."
                checked={importConfirmed}
                disabled={importing}
                onChange={(e) => setImportConfirmed(e.target.checked)}
              />
            </div>
          )}
        </div>
      </Modal>
    </div>
  );
}
