import { useCallback, useEffect, useState } from 'react';
import { FolderTree, Pencil, Ruler, Trash2 } from 'lucide-react';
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
  Textarea,
} from '../components/ui';
import {
  createCategory,
  deleteCategory,
  fetchCategories,
  updateCategory,
} from '../services/inventoryService';
import { normalizeApiError } from '../services/api';
import { useToastStore } from '../stores/toastStore';

export default function CategoriesPage() {
  const [categories, setCategories] = useState([]);
  const [search, setSearch] = useState('');
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [catModalOpen, setCatModalOpen] = useState(false);
  const [editingCat, setEditingCat] = useState(null);
  const [catForm, setCatForm] = useState({ name: '', description: '', is_active: true });
  const [catSaving, setCatSaving] = useState(false);
  const [catError, setCatError] = useState('');

  const [deleteTarget, setDeleteTarget] = useState(null);
  const [deleting, setDeleting] = useState(false);

  const addToast = useToastStore((s) => s.addToast);

  const loadData = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const catList = await fetchCategories(search ? { search } : {});
      setCategories(catList.filter((c) => String(c.name).toLowerCase() === 'apparel'));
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

  const handleConfirmDelete = async () => {
    if (!deleteTarget) return;
    setDeleting(true);
    try {
      await deleteCategory(deleteTarget.item.id);
      addToast({ title: 'Category deleted', variant: 'success' });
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
        title="Categories"
        description="Apparel is the active category for your women's clothing store. All products use Pieces (pcs) as their unit."
        actions={
          <div className="inline-flex items-center gap-2 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/60 px-3 py-1.5 text-xs font-medium text-[var(--text-secondary)]">
            <Ruler className="h-3.5 w-3.5 text-[var(--text-muted)]" />
            Default Unit: <Badge variant="info">Pieces (pcs)</Badge>
          </div>
        }
      >
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <SearchInput
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            onClear={() => setSearch('')}
            placeholder="Search categories..."
            className="w-full sm:w-64"
          />
        </div>
      </PageHeader>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading categories..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadData} />
      ) : (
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
            placeholder="e.g. Apparel"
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
