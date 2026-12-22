import { useCallback, useEffect, useState } from 'react';
import { FolderTree, Pencil, Plus, Ruler, Trash2 } from 'lucide-react';
import {
  Badge,
  Button,
  Checkbox,
  ConfirmDialog,
  ErrorState,
  IconButton,
  Input,
  LoadingSpinner,
  Modal,
  PageHeader,
  SearchInput,
  Table,
  Tabs,
  Textarea,
} from '../components/ui';
import {
  createCategory,
  createUnit,
  deleteCategory,
  deleteUnit,
  fetchCategories,
  fetchUnits,
  updateCategory,
  updateUnit,
} from '../services/inventoryService';
import { normalizeApiError } from '../services/api';
import { useToastStore } from '../stores/toastStore';

export default function CategoriesPage() {
  const [activeTab, setActiveTab] = useState('categories');
  const [categories, setCategories] = useState([]);
  const [units, setUnits] = useState([]);
  const [search, setSearch] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [catModalOpen, setCatModalOpen] = useState(false);
  const [editingCat, setEditingCat] = useState(null);
  const [catForm, setCatForm] = useState({ name: '', description: '', is_active: true });
  const [catSaving, setCatSaving] = useState(false);
  const [catError, setCatError] = useState('');

  const [unitModalOpen, setUnitModalOpen] = useState(false);
  const [editingUnit, setEditingUnit] = useState(null);
  const [unitForm, setUnitForm] = useState({
    name: '',
    short_name: '',
    allow_decimal: false,
    is_active: true,
  });
  const [unitSaving, setUnitSaving] = useState(false);
  const [unitError, setUnitError] = useState('');

  const [deleteTarget, setDeleteTarget] = useState(null);
  const [deleting, setDeleting] = useState(false);

  const addToast = useToastStore((s) => s.addToast);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const [catList, unitList] = await Promise.all([
        fetchCategories(search ? { search } : {}),
        fetchUnits(),
      ]);
      setCategories(catList.filter((c) => String(c.name).toLowerCase() === 'apparel'));
      setUnits(unitList);
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [search]);

  useEffect(() => {
    loadData();
  }, [loadData]);

  const openCatModal = (cat = null) => {
    setEditingCat(cat);
    setCatForm({
      name: cat?.name || '',
      description: cat?.description || '',
      is_active: cat ? Boolean(cat.is_active) : true,
    });
    setCatError('');
    setCatModalOpen(true);
  };

  const handleSaveCategory = async (e) => {
    e.preventDefault();
    if (!catForm.name.trim()) {
      setCatError('Category name is required.');
      return;
    }
    setCatSaving(true);
    setCatError('');
    try {
      if (editingCat) {
        await updateCategory(editingCat.id, catForm);
        addToast({ title: 'Category updated', variant: 'success' });
      } else {
        await createCategory(catForm);
        addToast({ title: 'Category created', variant: 'success' });
      }
      setCatModalOpen(false);
      loadData();
    } catch (err) {
      setCatError(normalizeApiError(err).message);
    } finally {
      setCatSaving(false);
    }
  };

  const openUnitModal = (unit = null) => {
    setEditingUnit(unit);
    setUnitForm({
      name: unit?.name || '',
      short_name: unit?.short_name || '',
      allow_decimal: unit ? Boolean(unit.allow_decimal) : false,
      is_active: unit ? Boolean(unit.is_active) : true,
    });
    setUnitError('');
    setUnitModalOpen(true);
  };

  const handleSaveUnit = async (e) => {
    e.preventDefault();
    if (!unitForm.name.trim() || !unitForm.short_name.trim()) {
      setUnitError('Unit name and abbreviation are required.');
      return;
    }
    setUnitSaving(true);
    setUnitError('');
    try {
      if (editingUnit) {
        await updateUnit(editingUnit.id, unitForm);
        addToast({ title: 'Unit updated', variant: 'success' });
      } else {
        await createUnit(unitForm);
        addToast({ title: 'Unit created', variant: 'success' });
      }
      setUnitModalOpen(false);
      loadData();
    } catch (err) {
      setUnitError(normalizeApiError(err).message);
    } finally {
      setUnitSaving(false);
    }
  };

  const handleConfirmDelete = async () => {
    if (!deleteTarget) return;
    setDeleting(true);
    try {
      if (deleteTarget.type === 'category') {
        await deleteCategory(deleteTarget.item.id);
        addToast({ title: 'Category deleted', variant: 'success' });
      } else {
        await deleteUnit(deleteTarget.item.id);
        addToast({ title: 'Unit deleted', variant: 'success' });
      }
      setDeleteTarget(null);
      loadData();
    } catch (err) {
      addToast({
        title: 'Cannot delete',
        description: normalizeApiError(err).message,
        variant: 'error',
      });
      setDeleteTarget(null);
    } finally {
      setDeleting(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Categories & Units"
        description="Apparel is the active category for your women's clothing store. Manage measurement units below."
        actions={
          activeTab === 'units' ? (
            <Button size="md" onClick={() => openUnitModal()}>
              <Plus className="h-4 w-4" />
              Add Unit
            </Button>
          ) : null
        }
      >
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <Tabs
          activeTab={activeTab}
          onChange={setActiveTab}
          tabs={[
            { id: 'categories', label: `Categories (${categories.length})` },
            { id: 'units', label: `Units (${units.length})` },
          ]}
        />
        {activeTab === 'categories' && (
          <SearchInput
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            onClear={() => setSearch('')}
            placeholder="Search categories..."
            className="w-full sm:w-64"
          />
        )}
        </div>
      </PageHeader>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading categories and units..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadData} />
      ) : activeTab === 'categories' ? (
        <Table
          emptyMessage="No categories found."
          columns={[
            {
              key: 'name',
              header: 'Category',
              render: (row) => (
                <div className="flex items-center gap-2">
                  <FolderTree className="h-4 w-4 text-[var(--text-muted)]" />
                  <span className="font-medium">{row.name}</span>
                </div>
              ),
            },
            {
              key: 'description',
              header: 'Description',
              render: (row) => row.description || '—',
            },
            {
              key: 'product_count',
              header: 'Products',
              align: 'right',
              render: (row) => <Badge variant="neutral">{row.product_count}</Badge>,
            },
            {
              key: 'is_active',
              header: 'Status',
              render: (row) => (
                <Badge variant={row.is_active ? 'success' : 'neutral'}>
                  {row.is_active ? 'Active' : 'Inactive'}
                </Badge>
              ),
            },
            {
              key: 'actions',
              header: 'Actions',
              align: 'right',
              render: (row) => (
                <div className="inline-flex items-center gap-1">
                  <IconButton
                    label="Edit category"
                    size="sm"
                    onClick={() => openCatModal(row)}
                  >
                    <Pencil className="h-3.5 w-3.5" />
                  </IconButton>
                  <IconButton
                    label="Delete category"
                    size="sm"
                    disabled={Number(row.product_count) > 0}
                    onClick={() => setDeleteTarget({ type: 'category', item: row })}
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </IconButton>
                </div>
              ),
            },
          ]}
          data={categories}
        />
      ) : (
        <Table
          emptyMessage="No units found."
          columns={[
            {
              key: 'name',
              header: 'Unit Name',
              render: (row) => (
                <div className="flex items-center gap-2">
                  <Ruler className="h-4 w-4 text-[var(--text-muted)]" />
                  <span className="font-medium">{row.name}</span>
                </div>
              ),
            },
            {
              key: 'short_name',
              header: 'Abbreviation',
              render: (row) => <Badge variant="info">{row.short_name}</Badge>,
            },
            {
              key: 'allow_decimal',
              header: 'Decimal Qty',
              render: (row) => (row.allow_decimal ? 'Yes' : 'Whole'),
            },
            {
              key: 'product_count',
              header: 'Products',
              align: 'right',
              render: (row) => <Badge variant="neutral">{row.product_count}</Badge>,
            },
            {
              key: 'is_active',
              header: 'Status',
              render: (row) => (
                <Badge variant={row.is_active ? 'success' : 'neutral'}>
                  {row.is_active ? 'Active' : 'Inactive'}
                </Badge>
              ),
            },
            {
              key: 'actions',
              header: 'Actions',
              align: 'right',
              render: (row) => (
                <div className="inline-flex items-center gap-1">
                  <IconButton
                    label="Edit unit"
                    size="sm"
                    onClick={() => openUnitModal(row)}
                  >
                    <Pencil className="h-3.5 w-3.5" />
                  </IconButton>
                  <IconButton
                    label="Delete unit"
                    size="sm"
                    disabled={Number(row.product_count) > 0}
                    onClick={() => setDeleteTarget({ type: 'unit', item: row })}
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                  </IconButton>
                </div>
              ),
            },
          ]}
          data={units}
        />
      )}

      {/* Category Modal */}
      <Modal
        open={catModalOpen}
        onClose={() => setCatModalOpen(false)}
        title={editingCat ? 'Edit Category' : 'Add Category'}
        size="sm"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setCatModalOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="category-form" size="sm" loading={catSaving}>
              {editingCat ? 'Save Changes' : 'Create Category'}
            </Button>
          </>
        }
      >
        <form id="category-form" onSubmit={handleSaveCategory} className="space-y-4">
          {catError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {catError}
            </p>
          )}
          <Input
            label="Category Name"
            required
            value={catForm.name}
            onChange={(e) => setCatForm((f) => ({ ...f, name: e.target.value }))}
            placeholder="e.g. Hardware"
          />
          <Textarea
            label="Description"
            value={catForm.description}
            onChange={(e) => setCatForm((f) => ({ ...f, description: e.target.value }))}
            placeholder="Optional description"
          />
          <Checkbox
            label="Active"
            description="Inactive categories are hidden from new product forms"
            checked={catForm.is_active}
            onChange={(e) => setCatForm((f) => ({ ...f, is_active: e.target.checked }))}
          />
        </form>
      </Modal>

      {/* Unit Modal */}
      <Modal
        open={unitModalOpen}
        onClose={() => setUnitModalOpen(false)}
        title={editingUnit ? 'Edit Unit' : 'Add Unit'}
        size="sm"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setUnitModalOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="unit-form" size="sm" loading={unitSaving}>
              {editingUnit ? 'Save Changes' : 'Create Unit'}
            </Button>
          </>
        }
      >
        <form id="unit-form" onSubmit={handleSaveUnit} className="space-y-4">
          {unitError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {unitError}
            </p>
          )}
          <Input
            label="Unit Name"
            required
            value={unitForm.name}
            onChange={(e) => setUnitForm((f) => ({ ...f, name: e.target.value }))}
            placeholder="e.g. Kilograms"
          />
          <Input
            label="Abbreviation"
            required
            value={unitForm.short_name}
            onChange={(e) => setUnitForm((f) => ({ ...f, short_name: e.target.value }))}
            placeholder="e.g. kg"
          />
          <Checkbox
            label="Allow Fractional Quantities"
            description="Enable decimal quantities (e.g. 1.500 kg)"
            checked={unitForm.allow_decimal}
            onChange={(e) =>
              setUnitForm((f) => ({ ...f, allow_decimal: e.target.checked }))
            }
          />
          <Checkbox
            label="Active"
            checked={unitForm.is_active}
            onChange={(e) => setUnitForm((f) => ({ ...f, is_active: e.target.checked }))}
          />
        </form>
      </Modal>

      <ConfirmDialog
        open={Boolean(deleteTarget)}
        onClose={() => setDeleteTarget(null)}
        onConfirm={handleConfirmDelete}
        loading={deleting}
        title="Confirm Delete"
        message={`Delete ${deleteTarget?.type} "${deleteTarget?.item?.name}"? This cannot be undone.`}
        confirmLabel="Delete"
      />
    </div>
  );
}
