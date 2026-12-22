import { useRef, useState } from 'react';
import {
  Check,
  Download,
  Eye,
  FileText,
  Pencil,
  RefreshCw,
  Trash2,
  Upload,
  X,
} from 'lucide-react';
import { Badge, Button, ConfirmDialog, IconButton, Modal } from './ui';
import {
  deleteProductDocument,
  fetchProductDocumentBlob,
  replaceProductDocument,
  updateProductDocument,
  uploadProductDocument,
} from '../services/inventoryService';
import { normalizeApiError } from '../services/api';
import { useToastStore } from '../stores/toastStore';
import { formatDate } from '../utils/formatters';

export const DOCUMENT_CATEGORIES = [
  'Product Catalogue',
  'Fabric Details',
  'Supplier Invoice',
  'Design Reference',
  'Other',
];

const ALLOWED_EXTENSIONS = ['.pdf', '.jpg', '.jpeg', '.png', '.doc', '.docx'];
const MAX_DOC_SIZE = 10 * 1024 * 1024;

function formatBytes(bytes) {
  const b = Number(bytes || 0);
  if (b < 1024) return `${b} B`;
  if (b < 1024 * 1024) return `${(b / 1024).toFixed(1)} KB`;
  return `${(b / (1024 * 1024)).toFixed(2)} MB`;
}

function isPreviewableMime(mime) {
  return mime === 'application/pdf' || String(mime || '').startsWith('image/');
}

export function ProductDocumentsPanel({
  productId = null,
  documents = [],
  onDocumentsChange,
  pendingFiles = [],
  onPendingFilesChange,
  readOnly = false,
}) {
  const [dragOver, setDragOver] = useState(false);
  const [selectedCategory, setSelectedCategory] = useState('Product Catalogue');
  const [uploading, setUploading] = useState(false);
  const [docError, setDocError] = useState('');

  const [editingDocId, setEditingDocId] = useState(null);
  const [editLabel, setEditLabel] = useState('');
  const [editCategory, setEditCategory] = useState('Other');

  const [deleteTarget, setDeleteTarget] = useState(null);
  const [deleting, setDeleting] = useState(false);

  const [previewDoc, setPreviewDoc] = useState(null);
  const [previewUrl, setPreviewUrl] = useState('');

  const browseRef = useRef(null);
  const replaceRef = useRef(null);
  const [replaceTargetId, setReplaceTargetId] = useState(null);
  const addToast = useToastStore((s) => s.addToast);

  const validateFiles = (fileList) => {
    const valid = [];
    for (const file of fileList) {
      const lower = file.name.toLowerCase();
      const hasExt = ALLOWED_EXTENSIONS.some((ext) => lower.endsWith(ext));
      if (!hasExt) {
        setDocError(`Unsupported file type: ${file.name}. Allowed: PDF, JPG, JPEG, PNG, DOC, DOCX.`);
        continue;
      }
      if (file.size <= 0 || file.size > MAX_DOC_SIZE) {
        setDocError(`File ${file.name} must be between 1 B and 10 MB.`);
        continue;
      }
      valid.push(file);
    }
    return valid;
  };

  const handleFilesSelected = async (fileList) => {
    setDocError('');
    const files = validateFiles(Array.from(fileList || []));
    if (files.length === 0) return;

    if (!productId) {
      const queued = files.map((f) => ({
        tempId: `${Date.now()}_${Math.random().toString(36).slice(2)}`,
        file: f,
        display_name: f.name,
        category: selectedCategory,
        file_size: f.size,
      }));
      onPendingFilesChange?.([...pendingFiles, ...queued]);
      return;
    }

    setUploading(true);
    try {
      const added = [];
      for (const file of files) {
        const doc = await uploadProductDocument(productId, file, selectedCategory, file.name);
        if (doc) added.push(doc);
      }
      onDocumentsChange?.([...added, ...documents]);
      addToast({
        title: added.length === 1 ? 'Document uploaded' : `${added.length} documents uploaded`,
        variant: 'success',
      });
    } catch (err) {
      setDocError(normalizeApiError(err).message);
    } finally {
      setUploading(false);
    }
  };

  const handleSaveMeta = async (docId) => {
    if (!editLabel.trim()) {
      setDocError('Document label cannot be empty.');
      return;
    }
    try {
      const updated = await updateProductDocument(productId, docId, {
        display_name: editLabel.trim(),
        category: editCategory,
      });
      onDocumentsChange?.(documents.map((d) => (d.id === docId ? updated : d)));
      setEditingDocId(null);
      addToast({ title: 'Document updated', variant: 'success' });
    } catch (err) {
      setDocError(normalizeApiError(err).message);
    }
  };

  const handleReplaceFile = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';
    if (!file || !replaceTargetId) return;
    const valid = validateFiles([file]);
    if (valid.length === 0) return;

    setUploading(true);
    try {
      const updated = await replaceProductDocument(productId, replaceTargetId, valid[0]);
      onDocumentsChange?.(documents.map((d) => (d.id === replaceTargetId ? updated : d)));
      addToast({ title: 'Document replaced', variant: 'success' });
    } catch (err) {
      setDocError(normalizeApiError(err).message);
    } finally {
      setUploading(false);
      setReplaceTargetId(null);
    }
  };

  const handleDownload = async (doc) => {
    try {
      const blob = await fetchProductDocumentBlob(productId, doc.id, false);
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = doc.original_filename || doc.display_name || 'document';
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch (err) {
      addToast({ title: 'Download failed', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const handlePreview = async (doc) => {
    try {
      const blob = await fetchProductDocumentBlob(productId, doc.id, true);
      const url = URL.createObjectURL(blob);
      setPreviewUrl(url);
      setPreviewDoc(doc);
    } catch (err) {
      addToast({ title: 'Preview failed', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const closePreview = () => {
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    setPreviewUrl('');
    setPreviewDoc(null);
  };

  const handleConfirmDelete = async () => {
    if (!deleteTarget) return;
    setDeleting(true);
    try {
      await deleteProductDocument(productId, deleteTarget.id);
      onDocumentsChange?.(documents.filter((d) => d.id !== deleteTarget.id));
      addToast({ title: 'Document deleted', variant: 'info' });
      setDeleteTarget(null);
    } catch (err) {
      addToast({ title: 'Delete failed', description: normalizeApiError(err).message, variant: 'error' });
    } finally {
      setDeleting(false);
    }
  };

  return (
    <div className="space-y-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/20 p-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h4 className="text-xs font-semibold uppercase tracking-wide text-[var(--text-primary)]">
            Product Documents (Optional)
          </h4>
          <p className="text-[11px] text-[var(--text-muted)]">
            PDF, JPG, PNG, DOC, DOCX · Max 10 MB per file
          </p>
        </div>
        {!readOnly && (
          <div className="flex items-center gap-2">
            <select
              aria-label="Document category"
              value={selectedCategory}
              onChange={(e) => setSelectedCategory(e.target.value)}
              className="h-9 rounded-lg border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2.5 text-xs text-[var(--text-primary)] focus:border-[var(--accent)] focus:outline-none focus:ring-2 focus:ring-[var(--accent)]/30"
            >
              {DOCUMENT_CATEGORIES.map((cat) => (
                <option key={cat} value={cat}>
                  {cat}
                </option>
              ))}
            </select>
            <input
              ref={browseRef}
              type="file"
              multiple
              accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
              onChange={(e) => {
                handleFilesSelected(e.target.files);
                e.target.value = '';
              }}
              className="hidden"
            />
            <input
              ref={replaceRef}
              type="file"
              accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
              onChange={handleReplaceFile}
              className="hidden"
            />
            <Button
              type="button"
              variant="outline"
              size="sm"
              loading={uploading}
              onClick={() => browseRef.current?.click()}
            >
              <Upload className="h-3.5 w-3.5" />
              Browse Files
            </Button>
          </div>
        )}
      </div>

      {!readOnly && (
        <div
          onDragOver={(e) => {
            e.preventDefault();
            setDragOver(true);
          }}
          onDragLeave={() => setDragOver(false)}
          onDrop={(e) => {
            e.preventDefault();
            setDragOver(false);
            handleFilesSelected(e.dataTransfer.files);
          }}
          className={`rounded-lg border-2 border-dashed px-4 py-4 text-center text-xs transition-colors ${
            dragOver
              ? 'border-blue-500 bg-blue-50/60 text-blue-700 dark:bg-blue-950/30 dark:text-blue-300'
              : 'border-[var(--border-color)] text-[var(--text-muted)]'
          }`}
        >
          Drag &amp; drop product documents here, or click <strong>Browse Files</strong> (multiple files supported).
        </div>
      )}

      {docError && (
        <p className="text-xs font-medium text-rose-600 dark:text-rose-400">{docError}</p>
      )}

      {/* Pending files when creating a new product */}
      {!productId && pendingFiles.length > 0 && (
        <div className="space-y-1.5">
          {pendingFiles.map((pf) => (
            <div
              key={pf.tempId}
              className="flex items-center justify-between gap-2 rounded-md border border-[var(--border-color)] bg-[var(--bg-surface)] px-3 py-2 text-xs"
            >
              <div className="flex min-w-0 items-center gap-2">
                <FileText className="h-4 w-4 shrink-0 text-blue-500" />
                <div className="min-w-0">
                  <p className="truncate font-medium text-[var(--text-primary)]">{pf.display_name}</p>
                  <p className="text-[11px] text-[var(--text-muted)]">
                    {pf.category} · {formatBytes(pf.file_size)} · Queued for upload on save
                  </p>
                </div>
              </div>
              <IconButton
                label="Remove queued document"
                size="sm"
                onClick={() =>
                  onPendingFilesChange?.(pendingFiles.filter((x) => x.tempId !== pf.tempId))
                }
              >
                <X className="h-3.5 w-3.5 text-rose-500" />
              </IconButton>
            </div>
          ))}
        </div>
      )}

      {/* Saved documents */}
      {documents.length === 0 && (!pendingFiles || pendingFiles.length === 0) ? (
        <p className="py-2 text-center text-xs text-[var(--text-muted)]">
          No documents attached to this product.
        </p>
      ) : (
        documents.length > 0 && (
          <div className="space-y-1.5">
            {documents.map((doc) => (
              <div
                key={doc.id}
                className="flex flex-wrap items-center justify-between gap-2 rounded-md border border-[var(--border-color)] bg-[var(--bg-surface)] px-3 py-2 text-xs"
              >
                {editingDocId === doc.id ? (
                  <div className="flex flex-1 flex-wrap items-center gap-2">
                    <input
                      type="text"
                      value={editLabel}
                      onChange={(e) => setEditLabel(e.target.value)}
                      className="h-7 flex-1 rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-xs"
                    />
                    <select
                      value={editCategory}
                      onChange={(e) => setEditCategory(e.target.value)}
                      className="h-7 rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-xs"
                    >
                      {DOCUMENT_CATEGORIES.map((cat) => (
                        <option key={cat} value={cat}>
                          {cat}
                        </option>
                      ))}
                    </select>
                    <IconButton label="Save label" size="sm" onClick={() => handleSaveMeta(doc.id)}>
                      <Check className="h-3.5 w-3.5 text-emerald-600" />
                    </IconButton>
                    <IconButton label="Cancel edit" size="sm" onClick={() => setEditingDocId(null)}>
                      <X className="h-3.5 w-3.5" />
                    </IconButton>
                  </div>
                ) : (
                  <>
                    <div className="flex min-w-0 flex-1 items-center gap-2.5">
                      <FileText className="h-4 w-4 shrink-0 text-blue-500" />
                      <div className="min-w-0">
                        <p className="truncate font-medium text-[var(--text-primary)]">
                          {doc.display_name}
                        </p>
                        <div className="mt-0.5 flex flex-wrap items-center gap-2 text-[11px] text-[var(--text-muted)]">
                          <Badge variant="neutral">{doc.category}</Badge>
                          <span>{doc.original_filename}</span>
                          <span>· {formatBytes(doc.file_size)}</span>
                          <span>· {formatDate(doc.created_at)}</span>
                        </div>
                      </div>
                    </div>
                    <div className="flex items-center gap-1">
                      {isPreviewableMime(doc.mime_type) && (
                        <IconButton label="Preview document" size="sm" onClick={() => handlePreview(doc)}>
                          <Eye className="h-3.5 w-3.5" />
                        </IconButton>
                      )}
                      <IconButton label="Download document" size="sm" onClick={() => handleDownload(doc)}>
                        <Download className="h-3.5 w-3.5" />
                      </IconButton>
                      {!readOnly && (
                        <>
                          <IconButton
                            label="Rename document"
                            size="sm"
                            onClick={() => {
                              setEditingDocId(doc.id);
                              setEditLabel(doc.display_name);
                              setEditCategory(doc.category);
                            }}
                          >
                            <Pencil className="h-3.5 w-3.5" />
                          </IconButton>
                          <IconButton
                            label="Replace document"
                            size="sm"
                            onClick={() => {
                              setReplaceTargetId(doc.id);
                              replaceRef.current?.click();
                            }}
                          >
                            <RefreshCw className="h-3.5 w-3.5" />
                          </IconButton>
                          <IconButton
                            label="Delete document"
                            size="sm"
                            onClick={() => setDeleteTarget(doc)}
                          >
                            <Trash2 className="h-3.5 w-3.5 text-rose-500" />
                          </IconButton>
                        </>
                      )}
                    </div>
                  </>
                )}
              </div>
            ))}
          </div>
        )
      )}

      <ConfirmDialog
        open={Boolean(deleteTarget)}
        onClose={() => setDeleteTarget(null)}
        onConfirm={handleConfirmDelete}
        loading={deleting}
        title="Delete Document"
        message={`Delete "${deleteTarget?.display_name || 'this document'}"? This file will be permanently removed.`}
        confirmLabel="Delete"
      />

      <Modal
        open={Boolean(previewDoc)}
        onClose={closePreview}
        title={previewDoc?.display_name || 'Document Preview'}
        size="xl"
      >
        {previewDoc && previewUrl && (
          previewDoc.mime_type === 'application/pdf' ? (
            <iframe
              src={previewUrl}
              title={previewDoc.display_name}
              className="h-[70vh] w-full rounded border border-[var(--border-color)]"
            />
          ) : (
            <div className="flex justify-center">
              <img
                src={previewUrl}
                alt={previewDoc.display_name}
                className="max-h-[70vh] rounded object-contain"
              />
            </div>
          )
        )}
      </Modal>
    </div>
  );
}
