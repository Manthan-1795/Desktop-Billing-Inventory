import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { ChevronDown, ChevronUp, Copy, Eye, ImagePlus, Info, Package, Pencil, Plus, Printer, RotateCcw, Sparkles, Trash2, X } from 'lucide-react';
import { BarcodeLabelModal } from '../components/BarcodeLabelModal';
import {
  Badge,
  Button,
  Card,
  CardContent,
  Checkbox,
  ErrorState,
  IconButton,
  Input,
  LoadingSpinner,
  Modal,
  PageHeader,
  Pagination,
  ProductThumbnail,
  SearchInput,
  Select,
  invalidateProductImageCache,
  Table,
  Textarea,
} from '../components/ui';
import { VariantColour, VariantQuantity, VariantSizeSection } from '../components/VariantSizeSection';
import {
  CLOTHING_COLOURS,
  CLOTHING_SIZES,
  formatVariantLabel,
  getColourHex,
} from '../utils/clothingVariants';
import {
  createProduct,
  deleteProduct,
  deleteProductImage,
  duplicateProduct,
  fetchCategories,
  fetchNextProductSku,
  fetchProductDetail,
  fetchProducts,
  fetchUnits,
  toggleProductStatus,
  updateProduct,
  uploadProductImage,
} from '../services/inventoryService';
import { normalizeApiError } from '../services/api';
import { executeIdempotentRequest } from '../utils/idempotency';
import { useToastStore } from '../stores/toastStore';
import { formatCurrency, formatDateTime, formatQuantity } from '../utils/formatters';

const productSchema = z.object({
  name: z.string().trim().min(1, 'Product name is required').max(180),
  sku: z.string().trim().min(1, 'SKU is required').max(64),
  barcode: z.string().trim().max(64).optional().or(z.literal('')),
  description: z.string().max(2000).optional().or(z.literal('')),
  hsn_code: z.string().trim().max(20).optional().or(z.literal('')),
  category_id: z.coerce.number().int().positive('Category is required'),
  unit_id: z.coerce.number().int().optional(),
  cost_price: z.coerce.number().min(0, 'Purchase price cannot be negative'),
  profit_percent: z.coerce
    .number()
    .min(0, 'Profit % cannot be negative')
    .max(1000, 'Profit % cannot exceed 1000%')
    .default(7),
  selling_price: z.coerce.number().min(0, 'Selling price cannot be negative'),
  mrp: z.union([z.coerce.number().min(0), z.literal('')]).optional(),
  gst_rate: z.coerce.number().min(0, 'GST cannot be negative').max(100, 'GST cannot exceed 100%'),
  tax_type: z.enum(['taxable', 'exempt', 'zero_rated', 'non_gst']),
  is_tax_inclusive: z.boolean().default(false),
  min_stock_level: z.coerce
    .number()
    .int('Minimum stock must be a whole number')
    .min(0, 'Minimum stock cannot be negative'),
  opening_stock: z.coerce
    .number()
    .int('Opening stock must be a whole number')
    .min(0, 'Opening stock cannot be negative')
    .optional(),
  is_active: z.boolean().default(true),
});

function calcSellingFromMarkup(cost, profitPct) {
  const c = Number(cost);
  const p = Number(profitPct);
  if (!Number.isFinite(c) || c < 0 || !Number.isFinite(p) || p < 0) return '';
  const costPaise = Math.round(c * 100);
  const profitBps = Math.round(p * 100);
  const sellPaise = Math.round(costPaise + (costPaise * profitBps) / 10000);
  return (sellPaise / 100).toFixed(2);
}

function getStockBadge(row) {
  const cur = Number(row.current_stock);
  const min = Number(row.min_stock_level);
  if (cur <= 0) return <Badge variant="danger">Out of stock</Badge>;
  if (min > 0 && cur <= min) return <Badge variant="warning">Low stock</Badge>;
  return <Badge variant="success">In stock</Badge>;
}

export default function ProductsPage({ onPurchaseCreated, onPurchaseCancel }) {
  const forPurchase = Boolean(onPurchaseCreated);
  const openedFromPurchase = useRef(false);
  const openingDefault = forPurchase ? '0' : '1';
  const [products, setProducts] = useState([]);
  const [pagination, setPagination] = useState({ page: 1, total_pages: 1, total: 0 });
  const [inventoryOverview, setInventoryOverview] = useState({
    total_pieces: 0,
    total_cost_value: '0.00',
    total_selling_value: '0.00',
    expected_profit: '0.00',
  });
  const [categories, setCategories] = useState([]);
  const [units, setUnits] = useState([]);

  const [search, setSearch] = useState('');
  const [categoryId, setCategoryId] = useState('');
  const [stockStatus, setStockStatus] = useState('all');
  const [activeFilter, setActiveFilter] = useState('all');
  const [sortBy, setSortBy] = useState('name');
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);

  const [formOpen, setFormOpen] = useState(false);
  const [editingProduct, setEditingProduct] = useState(null);
  const [formError, setFormError] = useState('');
  const productSubmitLockRef = useRef(false);
  const productKeyRef = useRef(null);
  const [selectedSizes, setSelectedSizes] = useState(['36', '38', '40']);
  const [selectedColours, setSelectedColours] = useState(['Black', 'Pink', 'Blue']);
  const [variantQtyMap, setVariantQtyMap] = useState({});
  const [variantPriceMap, setVariantPriceMap] = useState({});
  const [varyPriceByVariant, setVaryPriceByVariant] = useState(false);
  const [priceJumpEnabled, setPriceJumpEnabled] = useState(false);
  const [priceJumpBasePrice, setPriceJumpBasePrice] = useState('');
  const [priceJumpStep, setPriceJumpStep] = useState('40');
  const [existingVariantMap, setExistingVariantMap] = useState({});
  const [isSellingOverridden, setIsSellingOverridden] = useState(false);
  const [variantPriceEditorOpen, setVariantPriceEditorOpen] = useState(false);

  const [dupOpen, setDupOpen] = useState(false);
  const [dupSource, setDupSource] = useState(null);
  const [dupName, setDupName] = useState('');
  const [dupSku, setDupSku] = useState('');
  const [dupCopyVariants, setDupCopyVariants] = useState(true);
  const [dupCopyStock, setDupCopyStock] = useState(false);
  const [dupSaving, setDupSaving] = useState(false);
  const [dupError, setDupError] = useState('');
  const [imageFile, setImageFile] = useState(null);
  const [imagePreviewUrl, setImagePreviewUrl] = useState(null);
  const [removeExistingImage, setRemoveExistingImage] = useState(false);
  const [imageError, setImageError] = useState('');
  const imageInputRef = useRef(null);

  const [detailOpen, setDetailOpen] = useState(false);
  const [detailProduct, setDetailProduct] = useState(null);
  const [detailLoading, setDetailLoading] = useState(false);
  const [detailSizeSearch, setDetailSizeSearch] = useState('');
  const [detailColourSearch, setDetailColourSearch] = useState('');
  const [expandedProductIds, setExpandedProductIds] = useState({});
  const [deleteTarget, setDeleteTarget] = useState(null);
  const [deleteConfirmName, setDeleteConfirmName] = useState('');
  const [deleting, setDeleting] = useState(false);
  const [deleteError, setDeleteError] = useState('');
  const [a4SheetOpen, setA4SheetOpen] = useState(false);

  const toggleExpandProduct = (productId) => {
    setExpandedProductIds((prev) => ({ ...prev, [productId]: !prev[productId] }));
  };

  const addToast = useToastStore((s) => s.addToast);

  const {
    register,
    handleSubmit,
    reset,
    watch,
    setValue,
    getValues,
    formState: { errors, isSubmitting },
  } = useForm({
    resolver: zodResolver(productSchema),
  });
  const baseCostPrice = watch('cost_price');
  const baseProfitPercent = watch('profit_percent');
  const baseSellingPrice = watch('selling_price');
  const baseOpeningStock = watch('opening_stock');

  useEffect(() => {
    if (!formOpen || isSellingOverridden) return;
    if (baseCostPrice === '' || baseCostPrice === undefined || baseCostPrice === null) return;
    const calc = calcSellingFromMarkup(baseCostPrice, baseProfitPercent ?? 7);
    if (calc !== '') {
      setValue('selling_price', calc, { shouldValidate: false });
    }
  }, [formOpen, isSellingOverridden, baseCostPrice, baseProfitPercent, setValue]);

  const loadMeta = useCallback(async () => {
    try {
      const [cats, unitList] = await Promise.all([fetchCategories(), fetchUnits()]);
      const apparelOnly = cats.filter((c) => String(c.name).toLowerCase() === 'apparel');
      setCategories(apparelOnly.length > 0 ? apparelOnly : cats);
      setUnits(unitList);
      if (forPurchase && (!cats.length || !unitList.length)) {
        setError('Add a product category and unit before creating a product.');
      }
    } catch (err) {
      if (forPurchase) setError(normalizeApiError(err).message);
    }
  }, [forPurchase]);

  const loadProducts = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await fetchProducts({
        page,
        per_page: 12,
        search: search || undefined,
        category_id: categoryId || undefined,
        stock_status: stockStatus,
        is_active: activeFilter,
        sort_by: sortBy,
      });
      setProducts(res.items || []);
      setPagination(res.pagination || { page: 1, total_pages: 1, total: 0 });
      if (res.financial_summary) {
        setInventoryOverview(res.financial_summary);
      }
    } catch (err) {
      setError(normalizeApiError(err).message);
    } finally {
      setLoading(false);
    }
  }, [page, search, categoryId, stockStatus, activeFilter, sortBy]);

  useEffect(() => {
    loadMeta();
  }, [loadMeta]);

  useEffect(() => {
    if (!forPurchase) loadProducts();
  }, [loadProducts, forPurchase]);

  useEffect(() => {
    if (forPurchase) return;
    const onInventoryUpdated = () => loadProducts();
    window.addEventListener('inventory-updated', onInventoryUpdated);
    return () => window.removeEventListener('inventory-updated', onInventoryUpdated);
  }, [loadProducts, forPurchase]);

  const resetImageState = () => {
    setImageFile(null);
    setRemoveExistingImage(false);
    setImageError('');
    setImagePreviewUrl((prev) => {
      if (prev) URL.revokeObjectURL(prev);
      return null;
    });
    if (imageInputRef.current) {
      imageInputRef.current.value = '';
    }
  };

  const openCreateModal = async () => {
    setEditingProduct(null);
    setFormError('');
    resetImageState();
    const initSizes = ['36', '38', '40'];
    const initColours = ['Black', 'Pink', 'Blue'];
    const initQtyMap = {};
    for (const sz of initSizes) {
      for (const col of initColours) {
        initQtyMap[`${sz}||${col}`] = openingDefault;
      }
    }
    setSelectedSizes(initSizes);
    setSelectedColours(initColours);
    setVariantQtyMap(initQtyMap);
    setVariantPriceMap({});
    setVaryPriceByVariant(false);
    setPriceJumpEnabled(false);
    setPriceJumpBasePrice('');
    setPriceJumpStep('40');
    setExistingVariantMap({});
    setIsSellingOverridden(false);
    setVariantPriceEditorOpen(false);
    const pcsUnit = units.find((u) => String(u.short_name).toLowerCase() === 'pcs') || units[0];
    reset({
      name: '',
      sku: '',
      barcode: '',
      description: '',
      hsn_code: '',
      category_id: categories[0]?.id || '',
      unit_id: pcsUnit?.id || '',
      cost_price: '',
      profit_percent: 7,
      selling_price: '',
      mrp: '',
      gst_rate: 18,
      tax_type: 'taxable',
      is_tax_inclusive: false,
      min_stock_level: '',
      opening_stock: openingDefault,
      is_active: true,
    });
    setFormOpen(true);
    try {
      const nextSku = await fetchNextProductSku('CL');
      if (nextSku && !getValues('sku')) {
        setValue('sku', nextSku);
      }
    } catch {
      // Optional auto-SKU fallback
    }
  };

  useEffect(() => {
    if (!forPurchase || openedFromPurchase.current || !units.length || !categories.length) return;
    openedFromPurchase.current = true;
    openCreateModal();
  }, [forPurchase, categories, units]);

  const closeProductForm = () => {
    if (isSubmitting || variantPriceEditorOpen) return;
    resetImageState();
    setFormOpen(false);
    if (forPurchase) onPurchaseCancel();
  };

  const openEditModal = async (product) => {
    setEditingProduct(product);
    setFormError('');
    resetImageState();
    const vars = (product.variants || []).filter((v) => v.size !== 'Default' || v.colour !== 'Default');
    const sizes = [...new Set(vars.map((v) => v.size))];
    const colours = [...new Set(vars.map((v) => v.colour))];
    const qtyMap = {};
    const priceMap = {};
    const exMap = {};
    let hasCustomPrice = false;
    vars.forEach((v) => {
      const k = `${v.size}||${v.colour}`;
      qtyMap[k] = String(Number(v.current_stock || 0));
      if (v.cost_price !== null || v.selling_price !== null) {
        hasCustomPrice = true;
      }
      priceMap[k] = {
        cost_price: v.cost_price !== null && v.cost_price !== undefined ? String(v.cost_price) : '',
        profit_percent: v.profit_percent !== null && v.profit_percent !== undefined ? String(v.profit_percent) : '',
        selling_price: v.selling_price !== null && v.selling_price !== undefined ? String(v.selling_price) : '',
        is_selling_price_overridden: Boolean(v.is_selling_price_overridden),
      };
      exMap[k] = v;
    });
    const jumpEnabled = Boolean(product.price_jump_enabled);
    setSelectedSizes([...sizes].sort((a, b) => Number(a) - Number(b)));
    setSelectedColours(colours);
    setVariantQtyMap(qtyMap);
    setVariantPriceMap(priceMap);
    setVaryPriceByVariant(hasCustomPrice || jumpEnabled);
    setPriceJumpEnabled(jumpEnabled);
    setPriceJumpBasePrice(
      product.price_jump_base_price !== null && product.price_jump_base_price !== undefined
        ? String(product.price_jump_base_price)
        : String(product.selling_price ?? '')
    );
    setPriceJumpStep(
      product.price_jump_step !== null && product.price_jump_step !== undefined
        ? String(product.price_jump_step)
        : '40'
    );
    setExistingVariantMap(exMap);
    setIsSellingOverridden(Boolean(product.is_selling_price_overridden));
    setVariantPriceEditorOpen(false);
    const apparelCat = categories.find((c) => String(c.name).toLowerCase() === 'apparel') || categories[0];
    reset({
      name: product.name,
      sku: product.sku,
      barcode: product.barcode || '',
      description: product.description || '',
      hsn_code: product.hsn_code || '',
      category_id: apparelCat ? apparelCat.id : product.category_id,
      unit_id: (units.find((u) => String(u.short_name).toLowerCase() === 'pcs') || units[0])?.id || product.unit_id,
      cost_price: Number(product.cost_price),
      profit_percent: Number(product.profit_percent ?? 7),
      selling_price: Number(product.selling_price),
      mrp: product.mrp !== null && product.mrp !== undefined ? Number(product.mrp) : '',
      gst_rate: Number(product.gst_rate),
      tax_type: product.tax_type || 'taxable',
      is_tax_inclusive: Boolean(product.is_tax_inclusive),
      min_stock_level: Number(product.min_stock_level),
      is_active: Boolean(product.is_active),
    });
    setFormOpen(true);
    try {
      const full = await fetchProductDetail(product.id);
      if (full?.documents) {
        setFormDocuments(full.documents);
      }
    } catch {
      // Ignore secondary fetch error
    }
  };

  const openDuplicateModal = async (product) => {
    setDupSource(product);
    setDupName(`${product.name} (Copy)`);
    setDupSku('');
    setDupCopyVariants(true);
    setDupCopyStock(false);
    setDupError('');
    setDupOpen(true);
    try {
      const nextSku = await fetchNextProductSku('CL');
      if (nextSku) setDupSku(nextSku);
    } catch {
      // User can enter SKU manually
    }
  };

  const handleDuplicateSubmit = async (e) => {
    e.preventDefault();
    if (!dupSource) return;
    if (!dupName.trim() || !dupSku.trim()) {
      setDupError('Product name and SKU are required.');
      return;
    }
    setDupSaving(true);
    setDupError('');
    try {
      await duplicateProduct(dupSource.id, {
        name: dupName.trim(),
        sku: dupSku.trim(),
        copy_variants: dupCopyVariants,
        copy_opening_stock: dupCopyStock,
      });
      addToast({ title: 'Product duplicated successfully', variant: 'success' });
      setDupOpen(false);
      loadProducts();
    } catch (err) {
      setDupError(normalizeApiError(err).message);
    } finally {
      setDupSaving(false);
    }
  };

  const handleImageSelect = (e) => {
    const file = e.target.files?.[0];
    setImageError('');
    if (!file) return;

    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
    if (!allowedTypes.includes(file.type)) {
      setImageError('Only JPG, JPEG, PNG, and WebP images are allowed.');
      e.target.value = '';
      return;
    }
    if (file.size > 5 * 1024 * 1024) {
      setImageError('Product image must not exceed 5 MB.');
      e.target.value = '';
      return;
    }

    setImageFile(file);
    setRemoveExistingImage(false);
    setImagePreviewUrl((prev) => {
      if (prev) URL.revokeObjectURL(prev);
      return URL.createObjectURL(file);
    });
  };

  const handleRemoveImage = () => {
    setImageFile(null);
    setImageError('');
    setRemoveExistingImage(true);
    setImagePreviewUrl((prev) => {
      if (prev) URL.revokeObjectURL(prev);
      return null;
    });
    if (imageInputRef.current) {
      imageInputRef.current.value = '';
    }
  };

  const newVariantDefault = editingProduct ? '0' : openingDefault;

  const toggleSize = (sz) => {
    if (selectedSizes.includes(sz)) {
      const hasEditedNew = selectedColours.some((col) => {
        const key = `${sz}||${col}`;
        if (existingVariantMap[key]) return false;
        const q = String(variantQtyMap[key] ?? '').trim();
        const vp = variantPriceMap[key] || {};
        const hasCustom =
          (vp.cost_price !== undefined && String(vp.cost_price).trim() !== '') ||
          (vp.selling_price !== undefined && String(vp.selling_price).trim() !== '');
        return (q !== '' && q !== newVariantDefault) || hasCustom;
      });
      if (hasEditedNew && !window.confirm(`Remove Size ${sz} and discard its entered quantities/prices?`)) {
        return;
      }
      setSelectedSizes((prev) => prev.filter((x) => x !== sz));
      setVariantQtyMap((prev) => {
        const next = { ...prev };
        for (const col of selectedColours) {
          if (!existingVariantMap[`${sz}||${col}`]) delete next[`${sz}||${col}`];
        }
        return next;
      });
      return;
    }

    setSelectedSizes((prev) => [...prev, sz].sort((a, b) => Number(a) - Number(b)));
    setVariantQtyMap((prev) => {
      const next = { ...prev };
      for (const col of selectedColours) {
        const key = `${sz}||${col}`;
        if (!existingVariantMap[key] && next[key] === undefined) {
          next[key] = newVariantDefault;
        }
      }
      return next;
    });
  };

  const toggleColour = (col) => {
    if (selectedColours.includes(col)) {
      const hasEditedNew = selectedSizes.some((sz) => {
        const key = `${sz}||${col}`;
        if (existingVariantMap[key]) return false;
        const q = String(variantQtyMap[key] ?? '').trim();
        const vp = variantPriceMap[key] || {};
        const hasCustom =
          (vp.cost_price !== undefined && String(vp.cost_price).trim() !== '') ||
          (vp.selling_price !== undefined && String(vp.selling_price).trim() !== '');
        return (q !== '' && q !== newVariantDefault) || hasCustom;
      });
      if (hasEditedNew && !window.confirm(`Remove colour ${col} and discard its entered quantities/prices?`)) {
        return;
      }
      setSelectedColours((prev) => prev.filter((x) => x !== col));
      setVariantQtyMap((prev) => {
        const next = { ...prev };
        for (const sz of selectedSizes) {
          if (!existingVariantMap[`${sz}||${col}`]) delete next[`${sz}||${col}`];
        }
        return next;
      });
      return;
    }

    setSelectedColours((prev) => [...prev, col]);
    setVariantQtyMap((prev) => {
      const next = { ...prev };
      for (const sz of selectedSizes) {
        const key = `${sz}||${col}`;
        if (!existingVariantMap[key] && next[key] === undefined) {
          next[key] = newVariantDefault;
        }
      }
      return next;
    });
  };

  const orderedSelectedSizes = useMemo(
    () => [...selectedSizes].sort((a, b) => Number(a) - Number(b)),
    [selectedSizes]
  );

  const priceJumpPreview = useMemo(() => {
    const baseVal = priceJumpBasePrice !== '' ? Number(priceJumpBasePrice) : Number(baseSellingPrice || 0);
    const stepVal = priceJumpStep !== '' ? Number(priceJumpStep) : 40;
    const basePaise = Number.isFinite(baseVal) && baseVal >= 0 ? Math.round(baseVal * 100) : 0;
    const stepPaise = Number.isFinite(stepVal) && stepVal >= 0 ? Math.round(stepVal * 100) : 0;
    const lowestSizeNum = orderedSelectedSizes.length > 0 ? Number(orderedSelectedSizes[0]) : NaN;
    return orderedSelectedSizes.map((sz, idx) => {
      const numSz = Number(sz);
      const stepIndex = Number.isFinite(numSz) && Number.isFinite(lowestSizeNum)
        ? Math.max(0, Math.round((numSz - lowestSizeNum) / 2))
        : idx;
      return {
        size: sz,
        stepIndex,
        sellingPrice: ((basePaise + stepIndex * stepPaise) / 100).toFixed(2),
      };
    });
  }, [orderedSelectedSizes, priceJumpBasePrice, priceJumpStep, baseSellingPrice]);

  const priceJumpBySize = useMemo(() => {
    const map = new Map();
    for (const row of priceJumpPreview) {
      map.set(row.size, row.sellingPrice);
    }
    return map;
  }, [priceJumpPreview]);

  const matrixTotal = useMemo(() => {
    let sum = 0;
    for (const s of selectedSizes) {
      for (const c of selectedColours) {
        const val = Number(variantQtyMap[`${s}||${c}`] || 0);
        if (Number.isFinite(val) && val > 0) sum += val;
      }
    }
    return sum;
  }, [selectedSizes, selectedColours, variantQtyMap]);

  const financialSummary = useMemo(() => {
    const defCost = Math.max(0, Number(baseCostPrice || 0) || 0);
    const defSell = Math.max(0, Number(baseSellingPrice || 0) || 0);
    let purchasePaise = 0;
    let sellingPaise = 0;

    if (selectedSizes.length > 0 && selectedColours.length > 0) {
      for (const sz of selectedSizes) {
        for (const col of selectedColours) {
          const key = `${sz}||${col}`;
          const qty = Math.max(0, Math.floor(Number(variantQtyMap[key] || 0) || 0));
          if (qty <= 0) continue;
          const vp = variantPriceMap[key] || {};
          const unitCost =
            varyPriceByVariant && vp.cost_price !== undefined && String(vp.cost_price).trim() !== ''
              ? Math.max(0, Number(vp.cost_price) || 0)
              : defCost;
          let unitSell = defSell;
          if (varyPriceByVariant || priceJumpEnabled) {
            if (vp.is_selling_price_overridden && vp.selling_price !== undefined && String(vp.selling_price).trim() !== '') {
              unitSell = Math.max(0, Number(vp.selling_price) || 0);
            } else if (priceJumpEnabled && priceJumpBySize.has(sz)) {
              unitSell = Math.max(0, Number(priceJumpBySize.get(sz)) || 0);
            } else if (varyPriceByVariant && vp.selling_price !== undefined && String(vp.selling_price).trim() !== '') {
              unitSell = Math.max(0, Number(vp.selling_price) || 0);
            }
          }
          purchasePaise += qty * Math.round(unitCost * 100);
          sellingPaise += qty * Math.round(unitSell * 100);
        }
      }
    } else {
      const qty = editingProduct
        ? Math.max(0, Math.floor(Number(editingProduct.current_stock || 0) || 0))
        : Math.max(0, Math.floor(Number(baseOpeningStock || 0) || 0));
      if (qty > 0) {
        purchasePaise = qty * Math.round(defCost * 100);
        sellingPaise = qty * Math.round(defSell * 100);
      }
    }

    const profitPaise = sellingPaise - purchasePaise;
    return {
      totalPurchase: purchasePaise / 100,
      totalSelling: sellingPaise / 100,
      expectedProfit: profitPaise / 100,
    };
  }, [
    selectedSizes,
    selectedColours,
    variantQtyMap,
    variantPriceMap,
    varyPriceByVariant,
    priceJumpEnabled,
    priceJumpBySize,
    baseCostPrice,
    baseSellingPrice,
    baseOpeningStock,
    editingProduct,
  ]);

  const openDetailModal = useCallback(async (id) => {
    setDetailOpen(true);
    setDetailLoading(true);
    setDetailSizeSearch('');
    setDetailColourSearch('');
    try {
      const detail = await fetchProductDetail(id);
      setDetailProduct(detail);
    } catch (err) {
      addToast({ title: 'Failed to load details', description: normalizeApiError(err).message, variant: 'error' });
      setDetailOpen(false);
    } finally {
      setDetailLoading(false);
    }
  }, [addToast]);

  const productsLocation = useLocation();
  const productsNavigate = useNavigate();
  useEffect(() => {
    const viewId = productsLocation.state?.viewProductId;
    if (forPurchase || !viewId) return;
    productsNavigate(productsLocation.pathname, { replace: true, state: {} });
    openDetailModal(viewId);
  }, [forPurchase, productsLocation.state, productsLocation.pathname, productsNavigate, openDetailModal]);

  const onSubmit = async (values) => {
    setFormError('');
    const payload = {
      ...values,
      barcode: values.barcode || null,
      description: values.description || null,
      hsn_code: values.hsn_code || null,
      mrp: values.mrp === '' || values.mrp === undefined ? null : Number(values.mrp).toFixed(2),
      cost_price: Number(values.cost_price).toFixed(2),
      profit_percent: Number(values.profit_percent ?? 7).toFixed(2),
      selling_price: Number(values.selling_price).toFixed(2),
      is_selling_price_overridden: isSellingOverridden,
      gst_rate: Number(values.gst_rate).toFixed(2),
      min_stock_level: Math.round(Number(values.min_stock_level || 0)),
    };

    if (!editingProduct) {
      const standaloneStock = !forPurchase && !selectedSizes.length && !selectedColours.length;
      payload.opening_stock = standaloneStock ? Math.round(Number(values.opening_stock || 0)) : 0;
      if (forPurchase) payload.is_active = true;
    } else {
      delete payload.opening_stock;
    }

    if (priceJumpEnabled) {
      const jpBase = priceJumpBasePrice !== '' ? Number(priceJumpBasePrice) : Number(values.selling_price);
      const jpStep = priceJumpStep !== '' ? Number(priceJumpStep) : 40;
      if (!Number.isFinite(jpBase) || jpBase < 0 || !Number.isFinite(jpStep) || jpStep < 0) {
        setFormError('Price jumping base price and increment must be valid non-negative numbers.');
        return;
      }
      payload.price_jump_enabled = true;
      payload.price_jump_base_price = jpBase.toFixed(2);
      payload.price_jump_step = jpStep.toFixed(2);
    } else {
      payload.price_jump_enabled = false;
      payload.price_jump_base_price = priceJumpBasePrice !== '' ? Number(priceJumpBasePrice).toFixed(2) : null;
      payload.price_jump_step = priceJumpStep !== '' ? Number(priceJumpStep).toFixed(2) : null;
    }

    if (selectedSizes.length > 0 && selectedColours.length > 0) {
      const variants = [];
      for (const size of orderedSelectedSizes) {
        for (const colour of selectedColours) {
          const key = `${size}||${colour}`;
          const rawQty = forPurchase ? 0 : Number(variantQtyMap[key] || 0);
          if (!Number.isInteger(rawQty) || rawQty < 0) {
            setFormError(`Invalid quantity for Size ${size} / ${colour}. Must be a whole number (0 or greater).`);
            return;
          }
          const vp = variantPriceMap[key] || {};
          let vCost = null;
          let vProfit = null;
          let vSell = null;
          let vOverridden = false;
          if (varyPriceByVariant || priceJumpEnabled) {
            if (varyPriceByVariant && vp.cost_price !== undefined && String(vp.cost_price).trim() !== '') {
              const numCost = Number(vp.cost_price);
              if (!Number.isFinite(numCost) || numCost < 0) {
                setFormError(`Invalid cost price for Size ${size} / ${colour}.`);
                return;
              }
              vCost = numCost.toFixed(2);
            }
            if (varyPriceByVariant && vp.profit_percent !== undefined && String(vp.profit_percent).trim() !== '') {
              vProfit = Number(vp.profit_percent).toFixed(2);
            }
            if (vp.selling_price !== undefined && String(vp.selling_price).trim() !== '' && (vp.is_selling_price_overridden || !priceJumpEnabled)) {
              const numSell = Number(vp.selling_price);
              if (!Number.isFinite(numSell) || numSell < 0) {
                setFormError(`Invalid selling price for Size ${size} / ${colour}.`);
                return;
              }
              vSell = numSell.toFixed(2);
              vOverridden = Boolean(vp.is_selling_price_overridden);
            } else if (priceJumpEnabled && priceJumpBySize.has(size)) {
              vSell = priceJumpBySize.get(size);
              vOverridden = false;
            }
          }
          variants.push({
            size,
            colour,
            colour_hex: getColourHex(colour),
            cost_price: vCost,
            profit_percent: vProfit,
            selling_price: vSell,
            is_selling_price_overridden: vOverridden,
            opening_stock: rawQty,
            min_stock_level: Math.round(Number(values.min_stock_level || 0)),
            is_active: true,
          });
        }
      }
      payload.variants = variants;
    }

    if (productSubmitLockRef.current) return;
    productSubmitLockRef.current = true;
    try {
      let savedId;
      let createdProduct;
      if (editingProduct) {
        const res = await updateProduct(editingProduct.id, payload);
        savedId = res?.data?.id || editingProduct.id;
      } else {
        const { result: res } = await executeIdempotentRequest({
          keyRef: productKeyRef,
          prefix: 'prod',
          fn: (key) => createProduct(payload, key),
          alreadyCommittedMessage: 'This product has already been created.',
        });
        createdProduct = res?.data;
        savedId = createdProduct?.id;
      }

      if (savedId && imageFile) {
        try {
          const uploaded = await uploadProductImage(savedId, imageFile);
          if (createdProduct) createdProduct.image_path = uploaded?.data?.image_path;
          invalidateProductImageCache(savedId);
        } catch (imgErr) {
          addToast({
            title: editingProduct ? 'Product updated, but image upload failed' : 'Product created, but image upload failed',
            description: normalizeApiError(imgErr).message,
            variant: 'warning',
          });
          setFormOpen(false);
          resetImageState();
          if (forPurchase) onPurchaseCreated(createdProduct);
          else loadProducts();
          return;
        }
      } else if (savedId && editingProduct && removeExistingImage && editingProduct.image_path) {
        await deleteProductImage(savedId);
        invalidateProductImageCache(savedId);
      }

      addToast({ title: editingProduct ? 'Product updated' : 'Product created', variant: 'success' });
      setFormOpen(false);
      resetImageState();
      if (forPurchase) onPurchaseCreated(createdProduct);
      else loadProducts();
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      setFormError(normalizeApiError(err).message);
    } finally {
      productSubmitLockRef.current = false;
    }
  };

  const handleStatusToggle = async (product) => {
    try {
      await toggleProductStatus(product.id, !product.is_active);
      addToast({
        title: product.is_active ? 'Product deactivated' : 'Product activated',
        variant: 'info',
      });
      loadProducts();
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      addToast({ title: 'Status update failed', description: normalizeApiError(err).message, variant: 'error' });
    }
  };

  const openDeleteModal = (product) => {
    setDeleteTarget(product);
    setDeleteConfirmName('');
    setDeleteError('');
  };

  const handleConfirmDelete = async (e) => {
    if (e) e.preventDefault();
    if (!deleteTarget || deleting) return;
    if (deleteConfirmName.trim() !== String(deleteTarget.name || '').trim()) {
      setDeleteError('Please type the exact product name to confirm permanent deletion.');
      return;
    }
    setDeleting(true);
    setDeleteError('');
    try {
      await deleteProduct(deleteTarget.id);
      invalidateProductImageCache(deleteTarget.id);
      addToast({
        title: 'Product permanently deleted',
        description: `"${deleteTarget.name}" and its unused assets have been removed.`,
        variant: 'success',
      });
      if (detailProduct?.id === deleteTarget.id) {
        setDetailOpen(false);
        setDetailProduct(null);
      }
      setDeleteTarget(null);
      setDeleteConfirmName('');
      await loadProducts();
      window.dispatchEvent(new Event('inventory-updated'));
    } catch (err) {
      setDeleteError(normalizeApiError(err).message);
    } finally {
      setDeleting(false);
    }
  };

  if (forPurchase && !formOpen) {
    return (
      <Modal open title="Add Product" onClose={onPurchaseCancel} size="sm"
        footer={<Button variant="outline" onClick={onPurchaseCancel}>Back to purchase</Button>}>
        {error ? <p role="alert">{error}</p> : <LoadingSpinner label="Loading product form..." />}
      </Modal>
    );
  }

  return (
    <div className="space-y-6">
      {!forPurchase && <>
      <PageHeader
        title="Products"
        description="Manage product catalog, pricing, purchase taxes, and stock thresholds."
        actions={
          <div className="flex flex-wrap items-center gap-2">
            <Button variant="outline" size="md" onClick={() => setA4SheetOpen(true)}>
              <Printer className="h-4 w-4" />
              Print Barcodes
            </Button>
            <Button size="md" onClick={openCreateModal}>
              <Plus className="h-4 w-4" />
              Add Product
            </Button>
          </div>
        }
      >
        {/* Filters */}
        <div className="grid gap-3 md:grid-cols-4">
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
          placeholder="Search product name, SKU, barcode..."
          className="md:col-span-2"
        />
        <Select
          aria-label="Filter by stock status"
          value={stockStatus}
          onChange={(e) => {
            setStockStatus(e.target.value);
            setPage(1);
          }}
          options={[
            { value: 'all', label: 'All Stock Status' },
            { value: 'in_stock', label: 'In Stock' },
            { value: 'low_stock', label: 'Low Stock' },
            { value: 'out_of_stock', label: 'Out of Stock' },
          ]}
        />
        <Select
          aria-label="Filter by status and sort"
          value={`${activeFilter}|${sortBy}`}
          onChange={(e) => {
            const [act, sort] = e.target.value.split('|');
            setActiveFilter(act);
            setSortBy(sort);
            setPage(1);
          }}
          options={[
            { value: 'all|name', label: 'All · Sort: Name' },
            { value: '1|name', label: 'Active · Sort: Name' },
            { value: '0|name', label: 'Inactive · Sort: Name' },
            { value: 'all|current_stock', label: 'All · Sort: Stock' },
            { value: 'all|selling_price', label: 'All · Sort: Price' },
          ]}
        />
        </div>
      </PageHeader>

      {loading ? (
        <div className="py-12 text-center">
          <LoadingSpinner label="Loading products..." />
        </div>
      ) : error ? (
        <ErrorState description={error} onRetry={loadProducts} />
      ) : (
        <div className="space-y-4">
          {/* Inventory Financial Summary */}
          <div className="grid gap-3 sm:grid-cols-3">
            <Card>
              <CardContent className="px-4 py-3">
                <div className="flex items-center justify-between gap-2">
                  <span className="text-xs font-medium text-[var(--text-muted)]">
                    Total Cost Value
                  </span>
                  <span
                    title="Current inventory valued at purchase cost."
                    className="cursor-help text-[var(--text-muted)]"
                  >
                    <Info className="h-3.5 w-3.5" />
                  </span>
                </div>
                <p className="mt-1 text-lg font-semibold tabular-nums text-[var(--text-primary)]">
                  {formatCurrency(inventoryOverview.total_cost_value)}
                </p>
                <p className="mt-0.5 text-[11px] text-[var(--text-muted)]">
                  {formatQuantity(inventoryOverview.total_pieces)} pcs in active stock
                </p>
              </CardContent>
            </Card>

            <Card>
              <CardContent className="px-4 py-3">
                <div className="flex items-center justify-between gap-2">
                  <span className="text-xs font-medium text-[var(--text-muted)]">
                    Total Selling Value
                  </span>
                  <span
                    title="Potential revenue from selling current inventory."
                    className="cursor-help text-[var(--text-muted)]"
                  >
                    <Info className="h-3.5 w-3.5" />
                  </span>
                </div>
                <p className="mt-1 text-lg font-semibold tabular-nums text-[var(--text-primary)]">
                  {formatCurrency(inventoryOverview.total_selling_value)}
                </p>
                <p className="mt-0.5 text-[11px] text-[var(--text-muted)]">
                  Configured selling value
                </p>
              </CardContent>
            </Card>

            <Card className="border-emerald-200 bg-emerald-50/40 dark:border-emerald-900/60 dark:bg-emerald-950/20">
              <CardContent className="px-4 py-3">
                <div className="flex items-center justify-between gap-2">
                  <span className="text-xs font-medium text-emerald-700 dark:text-emerald-300">
                    Expected Profit
                  </span>
                  <span
                    title="Potential profit if all current inventory is sold."
                    className="cursor-help text-emerald-600 dark:text-emerald-400"
                  >
                    <Info className="h-3.5 w-3.5" />
                  </span>
                </div>
                <p className="mt-1 text-lg font-semibold tabular-nums text-emerald-800 dark:text-emerald-200">
                  {formatCurrency(inventoryOverview.expected_profit)}
                </p>
                <p className="mt-0.5 text-[11px] text-emerald-700/80 dark:text-emerald-300/80">
                  Estimated on current inventory
                </p>
              </CardContent>
            </Card>
          </div>

          {products.length === 0 ? (
            <Card>
              <CardContent className="py-10 text-center text-sm text-[var(--text-muted)]">
                No products match the current filters.
              </CardContent>
            </Card>
          ) : (
            <div className="space-y-3">
              {products.map((row) => {
                const allVars = row.variants || [];
                const clothingVars = allVars.filter(
                  (v) => v.size !== 'Default' || v.colour !== 'Default'
                );
                const displayVars = clothingVars.length > 0 ? clothingVars : allVars;
                const uniqueColours = [...new Set(displayVars.map((v) => v.colour || 'Default'))];
                const uniqueSizes = [...new Set(displayVars.map((v) => v.size || 'Default'))];
                const isExpanded = Boolean(expandedProductIds[row.id]);

                const sellPrices = allVars.length > 0
                  ? allVars.map((v) => Number(v.selling_price ?? row.selling_price ?? 0))
                  : [Number(row.selling_price ?? 0)];
                const minSell = Math.min(...sellPrices);
                const maxSell = Math.max(...sellPrices);
                const sellDisplay =
                  minSell !== maxSell
                    ? `${formatCurrency(minSell)} – ${formatCurrency(maxSell)}`
                    : formatCurrency(row.selling_price);

                // Group variants by colour (alphabetical), sizes ascending within each colour
                const groupedByColour = new Map();
                if (isExpanded && displayVars.length > 0) {
                  for (const v of displayVars) {
                    const col = v.colour || 'Default';
                    if (!groupedByColour.has(col)) groupedByColour.set(col, []);
                    groupedByColour.get(col).push(v);
                  }
                }
                const sortedColours = Array.from(groupedByColour.keys()).sort((a, b) =>
                  String(a).localeCompare(String(b), undefined, { sensitivity: 'base' })
                );
                const compareSizes = (a, b) => {
                  const na = Number(a.size);
                  const nb = Number(b.size);
                  if (Number.isFinite(na) && Number.isFinite(nb)) return na - nb;
                  return String(a.size || '').localeCompare(String(b.size || ''), undefined, {
                    numeric: true,
                    sensitivity: 'base',
                  });
                };

                return (
                  <Card key={row.id} className="overflow-hidden">
                    <CardContent className="p-4">
                      <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        {/* Left: Image + Name + SKU + Variant Summary */}
                        <div className="flex min-w-0 items-center gap-3.5">
                          <ProductThumbnail
                            productId={row.id}
                            imagePath={row.image_path}
                            name={row.name}
                            size="md"
                          />
                          <div className="min-w-0 space-y-1">
                            <div className="flex flex-wrap items-baseline gap-x-2.5 gap-y-0.5">
                              <h3 className="truncate text-base font-semibold text-[var(--text-primary)]">
                                {row.name}
                              </h3>
                              <span className="text-xs text-[var(--text-muted)]">
                                SKU: {row.sku}
                              </span>
                            </div>
                            <div className="flex flex-wrap items-center gap-2 text-xs text-[var(--text-secondary)]">
                              <span>
                                {uniqueColours.length} {uniqueColours.length === 1 ? 'Colour' : 'Colours'}
                                {' · '}
                                {uniqueSizes.length} {uniqueSizes.length === 1 ? 'Size' : 'Sizes'}
                                {' · '}
                                {displayVars.length} {displayVars.length === 1 ? 'Variant' : 'Variants'}
                              </span>
                              {displayVars.length > 0 && (
                                <button
                                  type="button"
                                  onClick={() => toggleExpandProduct(row.id)}
                                  className="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs font-medium text-[var(--accent-text)] hover:bg-[var(--accent-soft)] transition-colors cursor-pointer"
                                >
                                  {isExpanded ? (
                                    <>
                                      Hide Variants <ChevronUp className="h-3.5 w-3.5" />
                                    </>
                                  ) : (
                                    <>
                                      View Variants <ChevronDown className="h-3.5 w-3.5" />
                                    </>
                                  )}
                                </button>
                              )}
                            </div>
                          </div>
                        </div>

                        {/* Right: Selling Price + Total Stock + Status + Actions */}
                        <div className="flex flex-wrap items-center justify-between gap-4 border-t border-[var(--border-color)] pt-3 sm:border-t-0 sm:pt-0 sm:justify-end">
                          <div className="text-left sm:text-right">
                            <p className="text-[11px] font-medium text-[var(--text-muted)]">Selling Price</p>
                            <p className="text-sm font-semibold tabular-nums text-[var(--text-primary)]">
                              {sellDisplay}
                            </p>
                          </div>

                          <div className="text-left sm:text-right">
                            <p className="text-[11px] font-medium text-[var(--text-muted)]">Total Stock</p>
                            <p className="text-sm font-semibold tabular-nums text-[var(--text-primary)]">
                              {formatQuantity(row.current_stock)} {row.unit_short_name}
                            </p>
                          </div>

                          <div className="flex items-center gap-1.5">
                            {getStockBadge(row)}
                            {!row.is_active && <Badge variant="neutral">Inactive</Badge>}
                          </div>

                          <div className="flex items-center gap-1">
                            <IconButton label="View product details" size="sm" onClick={() => openDetailModal(row.id)}>
                              <Eye className="h-3.5 w-3.5" />
                            </IconButton>
                            <IconButton label="Edit product" size="sm" onClick={() => openEditModal(row)}>
                              <Pencil className="h-3.5 w-3.5" />
                            </IconButton>
                            <IconButton label="Duplicate product" size="sm" onClick={() => openDuplicateModal(row)}>
                              <Copy className="h-3.5 w-3.5" />
                            </IconButton>
                            <Button
                              variant="ghost"
                              size="sm"
                              onClick={() => handleStatusToggle(row)}
                            >
                              {row.is_active ? 'Disable' : 'Enable'}
                            </Button>
                            <span className="mx-0.5 h-4 w-px bg-[var(--border-color)]" aria-hidden="true" />
                            <IconButton
                              label="Delete product permanently"
                              size="sm"
                              onClick={() => openDeleteModal(row)}
                              className="text-rose-600 hover:bg-rose-50 dark:text-rose-400 dark:hover:bg-rose-950/40"
                            >
                              <Trash2 className="h-3.5 w-3.5" />
                            </IconButton>
                          </div>
                        </div>
                      </div>

                      {/* Expandable Colour-Wise Variant Breakdown */}
                      {isExpanded && sortedColours.length > 0 && (
                        <div className="mt-3.5 border-t border-[var(--border-color)] pt-3.5">
                          <div className="grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                            {sortedColours.map((colourName) => {
                              const colVars = [...groupedByColour.get(colourName)].sort(compareSizes);
                              const colHex = colVars[0]?.colour_hex || getColourHex(colourName);
                              return (
                                <div
                                  key={colourName}
                                  className="rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/35 p-2.5"
                                >
                                  <div className="mb-2 flex items-center justify-between gap-2 border-b border-[var(--border-color)] pb-1.5">
                                    <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[var(--text-primary)]">
                                      <span
                                        className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                                        style={{ backgroundColor: colHex }}
                                      />
                                      {colourName}
                                    </span>
                                    <span className="text-[11px] text-[var(--text-muted)]">
                                      {colVars.length} {colVars.length === 1 ? 'size' : 'sizes'}
                                    </span>
                                  </div>
                                  <div className="divide-y divide-[var(--border-color)]/60">
                                    {colVars.map((v) => {
                                      const cur = Number(v.current_stock);
                                      const min = Number(v.min_stock_level || row.min_stock_level || 0);
                                      return (
                                        <div
                                          key={v.id}
                                          className="flex items-center justify-between gap-2 py-1 text-xs"
                                        >
                                          <span className="font-medium text-[var(--text-primary)]">
                                            {v.size === 'Default' ? 'Default' : `Size ${v.size}`}
                                          </span>
                                          <div className="flex items-center gap-2">
                                            <span className="tabular-nums text-[var(--text-secondary)]">
                                              {formatQuantity(v.current_stock)} {row.unit_short_name}
                                            </span>
                                            {cur <= 0 ? (
                                              <Badge variant="danger">Out</Badge>
                                            ) : min > 0 && cur <= min ? (
                                              <Badge variant="warning">Low</Badge>
                                            ) : (
                                              <Badge variant="success">OK</Badge>
                                            )}
                                          </div>
                                        </div>
                                      );
                                    })}
                                  </div>
                                </div>
                              );
                            })}
                          </div>
                        </div>
                      )}
                    </CardContent>
                  </Card>
                );
              })}
            </div>
          )}

          <Pagination
            page={pagination.page}
            totalPages={pagination.total_pages}
            onPageChange={setPage}
          />
        </div>
      )}
      </>}

      {/* Create / Edit Product Modal */}
      <Modal
        open={formOpen}
        onClose={closeProductForm}
        title={editingProduct ? 'Edit Product' : 'Add Product'}
        size="xl"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={closeProductForm} disabled={isSubmitting}>
              Cancel
            </Button>
            <Button type="submit" form="product-form" size="sm" loading={isSubmitting}>
              {editingProduct ? 'Save Changes' : forPurchase ? 'Create & return to purchase' : 'Create Product'}
            </Button>
          </>
        }
      >
        <form id="product-form" onSubmit={handleSubmit(onSubmit)} className="space-y-4">
          {!editingProduct && (
            <p className="rounded-md bg-blue-50 px-3 py-2 text-xs text-blue-800 dark:bg-blue-950/40 dark:text-blue-200">
              {forPurchase
                ? 'This product will stay in your catalogue at zero stock, even if you cancel the purchase. Enter quantities on the purchase and receive it to add stock.'
                : 'Opening stock starts at 1 piece per selected size and colour. Enter only stock you already own. Record new deliveries in Purchases.'}
            </p>
          )}
          {formError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {formError}
            </p>
          )}
          {/* 1. Product Image (Optional) */}
          <div className="space-y-2 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/20 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <p className="text-xs font-semibold uppercase tracking-wide text-[var(--text-primary)]">
                  1. Product Image (Optional)
                </p>
                <p className="text-[11px] text-[var(--text-muted)]">
                  JPG, JPEG, PNG, or WebP · Max 5 MB
                </p>
              </div>
              <div className="flex items-center gap-2">
                <input
                  ref={imageInputRef}
                  type="file"
                  accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                  onChange={handleImageSelect}
                  className="hidden"
                />
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => imageInputRef.current?.click()}
                >
                  <ImagePlus className="h-3.5 w-3.5" />
                  {imagePreviewUrl || (!removeExistingImage && editingProduct?.image_path)
                    ? 'Replace Image'
                    : 'Upload Image'}
                </Button>
                {(imagePreviewUrl || (!removeExistingImage && editingProduct?.image_path)) && (
                  <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={handleRemoveImage}
                    className="text-rose-600 hover:text-rose-700 dark:text-rose-400"
                  >
                    <Trash2 className="h-3.5 w-3.5" />
                    Remove
                  </Button>
                )}
              </div>
            </div>
            <div className="flex items-center gap-3">
              <ProductThumbnail
                productId={editingProduct?.id}
                imagePath={removeExistingImage ? null : editingProduct?.image_path}
                previewUrl={imagePreviewUrl}
                name={editingProduct?.name || 'Product preview'}
                size="lg"
              />
              <div className="text-xs text-[var(--text-muted)]">
                {imageFile ? (
                  <p className="font-medium text-[var(--text-primary)]">
                    Selected: {imageFile.name} ({(imageFile.size / 1024).toFixed(0)} KB)
                  </p>
                ) : !removeExistingImage && editingProduct?.image_path ? (
                  <p>Current product image will be kept unless replaced or removed.</p>
                ) : (
                  <p>No image selected. A default placeholder will be shown.</p>
                )}
                {imageError && (
                  <p className="mt-1 font-medium text-rose-600 dark:text-rose-400">{imageError}</p>
                )}
              </div>
            </div>
          </div>

          {/* 2. Basic Information */}
          <div className="space-y-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/15 p-3">
            <h4 className="text-xs font-semibold uppercase tracking-wide text-[var(--text-primary)]">
              2. Basic Information
            </h4>
            <div className="grid gap-4 sm:grid-cols-2">
              <Input
                label="Product Name"
                required
                error={errors.name?.message}
                {...register('name')}
              />
              <div className="flex items-end gap-2">
                <div className="flex-1">
                  <Input
                    label="SKU / Code"
                    required
                    error={errors.sku?.message}
                    {...register('sku')}
                  />
                </div>
                {!editingProduct && (
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="mb-0.5 h-9 shrink-0"
                    onClick={async () => {
                      try {
                        const sku = await fetchNextProductSku('CL');
                        if (sku) setValue('sku', sku, { shouldValidate: true });
                      } catch {
                        // ignore
                      }
                    }}
                  >
                    <Sparkles className="h-3.5 w-3.5" />
                    Auto
                  </Button>
                )}
              </div>
              <Input
                label="Barcode"
                error={errors.barcode?.message}
                {...register('barcode')}
              />
              <Input
                label="HSN Code"
                error={errors.hsn_code?.message}
                {...register('hsn_code')}
              />
              <Select
                label="Category"
                required
                disabled={categories.length <= 1}
                error={errors.category_id?.message}
                options={categories.map((c) => ({ value: String(c.id), label: c.name }))}
                {...register('category_id')}
              />
              <div className="space-y-1.5">
                <label className="block text-sm font-medium text-[var(--text-primary)]">
                  Unit
                </label>
                <div className="flex h-10 items-center rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/60 px-3 text-sm font-medium text-[var(--text-secondary)]">
                  Pieces (pcs)
                </div>
              </div>
            </div>
          </div>

          {/* Section C: Size & Colour Configuration */}
          <div className="space-y-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/30 p-3">
            <div className="flex items-center justify-between">
              <h4 className="text-xs font-semibold uppercase tracking-wide text-[var(--text-primary)]">
                Size &amp; Colour Variants
              </h4>
              <span className="text-[11px] text-[var(--text-muted)]">
                {selectedSizes.length} sizes × {selectedColours.length} colours ({selectedSizes.length * selectedColours.length} variants)
              </span>
            </div>

            <div>
              <p className="mb-1.5 text-xs font-medium text-[var(--text-secondary)]">Sizes (32 – 60)</p>
              <div className="flex flex-wrap gap-1.5">
                {CLOTHING_SIZES.map((sz) => {
                  const active = selectedSizes.includes(sz);
                  return (
                    <button
                      key={sz}
                      type="button"
                      onClick={() => toggleSize(sz)}
                      className={`inline-flex items-center gap-1 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors ${
                        active
                          ? 'border-blue-600 bg-blue-600 text-white'
                          : 'border-[var(--border-color)] bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:bg-[var(--bg-hover)]'
                      }`}
                    >
                      {sz}
                      {active && <X className="h-3 w-3 opacity-80" />}
                    </button>
                  );
                })}
              </div>
            </div>

            <div>
              <p className="mb-1.5 text-xs font-medium text-[var(--text-secondary)]">Colours</p>
              <div className="flex flex-wrap gap-1.5">
                {CLOTHING_COLOURS.map((col) => {
                  const active = selectedColours.includes(col.name);
                  return (
                    <button
                      key={col.name}
                      type="button"
                      onClick={() => toggleColour(col.name)}
                      className={`inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors ${
                        active
                          ? 'border-blue-600 bg-blue-50 text-blue-700 dark:bg-blue-950/50 dark:text-blue-300'
                          : 'border-[var(--border-color)] bg-[var(--bg-surface)] text-[var(--text-secondary)] hover:bg-[var(--bg-hover)]'
                      }`}
                    >
                      <span
                        className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                        style={{ backgroundColor: col.hex }}
                      />
                      {col.name}
                      {active && <X className="h-3 w-3 opacity-70" />}
                    </button>
                  );
                })}
              </div>
            </div>

            {/* Section D: Variant Stock Matrix */}
            {selectedSizes.length > 0 && selectedColours.length > 0 && (
              <div className="space-y-2.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div>
                    <p className="text-xs font-medium text-[var(--text-secondary)]">
                      {editingProduct
                        ? 'Variant Stock Matrix (existing stock is read-only; new combinations accept opening stock)'
                        : forPurchase ? 'Variants for this purchase' : 'Opening Stock Matrix'}
                    </p>
                    <p className="text-[11px] text-[var(--text-muted)]">
                      {varyPriceByVariant
                        ? 'Variants use common pricing unless customized in the Variant Price Editor.'
                        : 'All variants inherit the common pricing in Section 4 below.'}
                    </p>
                  </div>
                  <div className="flex flex-wrap items-center gap-3">
                    <Checkbox
                      label="Different pricing by Size & Colour"
                      checked={varyPriceByVariant}
                      onChange={(e) => setVaryPriceByVariant(e.target.checked)}
                    />
                    <span className="text-xs font-semibold text-[var(--text-primary)]">
                      Total Qty: {formatQuantity(matrixTotal)}
                    </span>
                  </div>
                </div>

                {varyPriceByVariant && (
                  <div className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-[var(--bg-surface)] px-3 py-2 text-xs">
                    <div className="flex items-center gap-2">
                      <Badge variant="info">
                        {
                          Object.values(variantPriceMap).filter(
                            (vp) =>
                              (vp?.cost_price !== undefined && String(vp.cost_price).trim() !== '') ||
                              (vp?.selling_price !== undefined && String(vp.selling_price).trim() !== '')
                          ).length
                        }{' '}
                        custom priced
                      </Badge>
                      <span className="text-[11px] text-[var(--text-muted)]">
                        Common: {formatCurrency(baseCostPrice || 0)} → {formatCurrency(baseSellingPrice || 0)}
                      </span>
                    </div>
                    <div className="flex items-center gap-2">
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="h-7 text-xs"
                        onClick={() => setVariantPriceEditorOpen(true)}
                      >
                        <Pencil className="h-3 w-3" />
                        Edit Variant Prices
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        className="h-7 text-xs"
                        onClick={() => setVariantPriceMap({})}
                      >
                        <RotateCcw className="h-3 w-3" />
                        Apply Common Pricing to All
                      </Button>
                    </div>
                  </div>
                )}

                <div className="max-h-72 space-y-2.5 overflow-y-auto pr-1">
                  {orderedSelectedSizes.map((sz) => {
                    const sizeJumpSell = priceJumpEnabled ? priceJumpBySize.get(sz) : null;
                    return (
                      <VariantSizeSection
                        key={sz}
                        size={sz}
                        count={selectedColours.length}
                        quantityHeading={editingProduct || forPurchase ? 'Stock' : 'Opening Stock'}
                        priceHeading={varyPriceByVariant || priceJumpEnabled ? 'Selling Price' : null}
                        badge={sizeJumpSell != null && (
                          <span className="rounded bg-blue-50 px-1.5 py-0.5 font-medium text-blue-700 dark:bg-blue-950/50 dark:text-blue-300">
                            Price Jump: {formatCurrency(sizeJumpSell)}
                          </span>
                        )}
                      >
                        {selectedColours.map((col) => {
                          const key = `${sz}||${col}`;
                          const isExisting = Boolean(editingProduct && existingVariantMap[key]);
                          const vp = variantPriceMap[key] || {};
                          const hasCustom =
                            varyPriceByVariant &&
                            ((vp.cost_price !== undefined && String(vp.cost_price).trim() !== '') ||
                              (vp.selling_price !== undefined && String(vp.selling_price).trim() !== ''));
                          const effectiveSell =
                            vp.is_selling_price_overridden && vp.selling_price !== undefined && String(vp.selling_price).trim() !== ''
                              ? vp.selling_price
                              : priceJumpEnabled && sizeJumpSell !== undefined
                                ? sizeJumpSell
                                : hasCustom && vp.selling_price
                                  ? vp.selling_price
                                  : null;

                          return (
                            <tr key={key} className="hover:bg-[var(--bg-hover)]/30">
                              <VariantColour colour={col} />
                              {(varyPriceByVariant || priceJumpEnabled) && (
                                <td className="px-3 py-1.5 text-right">
                                  <button
                                    type="button"
                                    onClick={() => setVariantPriceEditorOpen(true)}
                                    className={`text-[11px] hover:underline ${
                                      hasCustom
                                        ? 'font-semibold text-blue-600 dark:text-blue-400'
                                        : priceJumpEnabled
                                          ? 'font-medium text-emerald-700 dark:text-emerald-400'
                                          : 'text-[var(--text-muted)]'
                                    }`}
                                  >
                                    {effectiveSell !== null
                                      ? `${formatCurrency(effectiveSell)}${hasCustom ? ' (Custom)' : priceJumpEnabled ? ' (Jump)' : ''}`
                                      : 'Common'}
                                  </button>
                                </td>
                              )}
                              <VariantQuantity
                                size={sz}
                                colour={col}
                                disabled={isExisting || forPurchase}
                                title={forPurchase ? 'Enter quantity on the purchase' : 'Quantity'}
                                value={variantQtyMap[key] ?? ''}
                                onChange={(e) => {
                                  const value = e.target.value;
                                  setVariantQtyMap((prev) => ({ ...prev, [key]: value }));
                                }}
                              />
                            </tr>
                          );
                        })}
                      </VariantSizeSection>
                    );
                  })}
                </div>
              </div>
            )}
          </div>

          {/* 4. Pricing & Profit */}
          <div className="space-y-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/15 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h4 className="text-xs font-semibold uppercase tracking-wide text-[var(--text-primary)]">
                4. Pricing, Profit &amp; Purchase Tax
              </h4>
              <div className="flex items-center gap-2">
                {isSellingOverridden ? (
                  <>
                    <Badge variant="warning">Manual Override</Badge>
                    <Button
                      type="button"
                      variant="ghost"
                      size="sm"
                      className="h-6 px-2 text-[11px]"
                      onClick={() => {
                        setIsSellingOverridden(false);
                        const calc = calcSellingFromMarkup(baseCostPrice || 0, baseProfitPercent ?? 7);
                        if (calc !== '') setValue('selling_price', calc, { shouldValidate: true });
                      }}
                    >
                      <RotateCcw className="h-3 w-3" />
                      Use Auto Price
                    </Button>
                  </>
                ) : (
                  <Badge variant="success">
                    Auto-Calculated · Profit{' '}
                    {formatCurrency(
                      Math.max(0, Number(baseSellingPrice || 0) - Number(baseCostPrice || 0))
                    )}
                  </Badge>
                )}
              </div>
            </div>

            <div className="grid gap-4 sm:grid-cols-3">
              <Input
                label="Purchase Price (₹)"
                hint={editingProduct ? undefined : 'Default cost per piece. You can adjust it on each supplier bill.'}
                type="number"
                step="0.01"
                min="0"
                required
                error={errors.cost_price?.message}
                {...register('cost_price')}
              />
              <Input
                label="Profit on Cost (%)"
                type="number"
                step="0.01"
                min="0"
                max="1000"
                required
                error={errors.profit_percent?.message}
                {...register('profit_percent')}
              />
              <Input
                label={isSellingOverridden ? 'Selling Price (₹ · Manual)' : 'Selling Price (₹ · Auto)'}
                type="number"
                step="0.01"
                min="0"
                required
                className={
                  !isSellingOverridden
                    ? 'bg-emerald-50/50 font-semibold text-emerald-900 dark:bg-emerald-950/20 dark:text-emerald-200'
                    : 'font-semibold'
                }
                error={errors.selling_price?.message}
                {...register('selling_price', {
                  onChange: () => setIsSellingOverridden(true),
                })}
              />
            </div>

            <div className="grid gap-4 sm:grid-cols-3">
              <Input
                label="MRP (Optional)"
                type="number"
                step="0.01"
                error={errors.mrp?.message}
                {...register('mrp')}
              />
              <Input
                label="Purchase GST Rate (%)"
                type="number"
                step="0.01"
                required
                error={errors.gst_rate?.message}
                {...register('gst_rate')}
              />
              <Select
                label="Purchase Tax Type"
                required
                error={errors.tax_type?.message}
                options={[
                  { value: 'taxable', label: 'Taxable' },
                  { value: 'exempt', label: 'Exempt' },
                  { value: 'zero_rated', label: 'Zero Rated' },
                  { value: 'non_gst', label: 'Non-GST' },
                ]}
                {...register('tax_type')}
              />
              <Input
                label="Minimum Stock Level"
                type="number"
                min="0"
                step="1"
                error={errors.min_stock_level?.message}
                {...register('min_stock_level')}
              />
              {!forPurchase && !editingProduct && selectedSizes.length === 0 && selectedColours.length === 0 && (
                <Input
                  label="Opening Stock"
                  type="number"
                  min="0"
                  step="1"
                  hint="Creates an opening entry in stock movements"
                  error={errors.opening_stock?.message}
                  {...register('opening_stock')}
                />
              )}
            </div>
          </div>

          {/* Product Financial Summary */}
          <div className="space-y-2.5 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/20 p-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h4 className="text-xs font-semibold uppercase tracking-wide text-[var(--text-primary)]">
                Product Financial Summary
              </h4>
              <span className="text-[11px] text-[var(--text-muted)]">
                Based on selling prices and current stock
              </span>
            </div>
            <div className="grid gap-3 sm:grid-cols-3">
              <div className="rounded-md border border-[var(--border-color)] bg-[var(--bg-surface)] px-3 py-2.5">
                <p className="text-[11px] font-medium text-[var(--text-muted)]">
                  Total Purchase Value
                </p>
                <p className="mt-1 text-base font-semibold tabular-nums text-[var(--text-primary)]">
                  {formatCurrency(financialSummary.totalPurchase)}
                </p>
              </div>
              <div className="rounded-md border border-blue-200 bg-blue-50/40 px-3 py-2.5 dark:border-blue-900/60 dark:bg-blue-950/20">
                <p className="text-[11px] font-medium text-blue-700 dark:text-blue-300">
                  Total Selling Value
                </p>
                <p className="mt-1 text-base font-semibold tabular-nums text-blue-800 dark:text-blue-200">
                  {formatCurrency(financialSummary.totalSelling)}
                </p>
              </div>
              <div
                className={`rounded-md border px-3 py-2.5 ${
                  financialSummary.expectedProfit < 0
                    ? 'border-rose-200 bg-rose-50/50 dark:border-rose-900/60 dark:bg-rose-950/20'
                    : 'border-emerald-200 bg-emerald-50/50 dark:border-emerald-900/60 dark:bg-emerald-950/20'
                }`}
              >
                <p
                  className={`text-[11px] font-medium ${
                    financialSummary.expectedProfit < 0
                      ? 'text-rose-700 dark:text-rose-300'
                      : 'text-emerald-700 dark:text-emerald-300'
                  }`}
                >
                  Total Expected Profit
                </p>
                <p
                  className={`mt-1 text-base font-semibold tabular-nums ${
                    financialSummary.expectedProfit < 0
                      ? 'text-rose-800 dark:text-rose-200'
                      : 'text-emerald-800 dark:text-emerald-200'
                  }`}
                >
                  {formatCurrency(financialSummary.expectedProfit)}
                </p>
              </div>
            </div>
          </div>

          {/* Description and Status */}
          <Textarea label="Description" rows={2} {...register('description')} />

          {!forPurchase && (
            <div className="flex flex-wrap gap-6">
              <Checkbox label="Active Product" {...register('is_active')} />
            </div>
          )}
        </form>
      </Modal>

      {/* Product Details Modal */}
      <Modal
        open={detailOpen}
        onClose={() => setDetailOpen(false)}
        title={detailProduct ? detailProduct.name : 'Product Details'}
        size="xl"
        footer={
          detailProduct && (
            <>
              <Button
                variant="outline"
                size="sm"
                onClick={() => {
                  setDetailOpen(false);
                  openDuplicateModal(detailProduct);
                }}
              >
                <Copy className="h-3.5 w-3.5" />
                Duplicate
              </Button>
              <Button
                variant="outline"
                size="sm"
                onClick={() => {
                  setDetailOpen(false);
                  openEditModal(detailProduct);
                }}
              >
                <Pencil className="h-3.5 w-3.5" />
                Edit Product
              </Button>
              <Button
                variant="danger"
                size="sm"
                onClick={() => openDeleteModal(detailProduct)}
              >
                <Trash2 className="h-3.5 w-3.5" />
                Delete Product
              </Button>
              <Button size="sm" onClick={() => setDetailOpen(false)}>
                Close
              </Button>
            </>
          )
        }
      >
        {detailLoading || !detailProduct ? (
          <div className="py-8 text-center">
            <LoadingSpinner label="Loading product details..." />
          </div>
        ) : (
          <div className="space-y-4">
            <div className="flex flex-col gap-4 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/50 p-4 text-xs sm:flex-row sm:items-start">
              <ProductThumbnail
                productId={detailProduct.id}
                imagePath={detailProduct.image_path}
                name={detailProduct.name}
                size="xl"
              />
              <div className="grid flex-1 gap-3 sm:grid-cols-3">
              <div>
                <span className="text-[var(--text-muted)]">SKU / Barcode</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {detailProduct.sku} {detailProduct.barcode ? `/ ${detailProduct.barcode}` : ''}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Category / Unit</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {detailProduct.category_name} · {detailProduct.unit_name}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Current / Min Stock</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {formatQuantity(detailProduct.current_stock)} / {formatQuantity(detailProduct.min_stock_level)} {detailProduct.unit_short_name}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Cost / Selling Price</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {formatCurrency(detailProduct.cost_price)} / {formatCurrency(detailProduct.selling_price)}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Purchase GST / HSN</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {Number(detailProduct.gst_rate)}% ({detailProduct.tax_type}) {detailProduct.hsn_code ? `· ${detailProduct.hsn_code}` : ''}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Status</span>
                <div className="mt-0.5">{getStockBadge(detailProduct)}</div>
              </div>
              </div>
            </div>

            <Card>
              <CardContent className="p-0">
                <div className="space-y-2.5 border-b border-[var(--border-color)] px-4 py-3">
                  <div className="text-xs font-semibold text-[var(--text-primary)]">
                    Size &amp; Colour Variant Stock
                  </div>
                  <div className="grid gap-2.5 sm:grid-cols-2">
                    <SearchInput
                      value={detailSizeSearch}
                      onChange={(e) => setDetailSizeSearch(e.target.value)}
                      onClear={() => setDetailSizeSearch('')}
                      placeholder="Filter by size (e.g. 36, 38)..."
                    />
                    <SearchInput
                      value={detailColourSearch}
                      onChange={(e) => setDetailColourSearch(e.target.value)}
                      onClear={() => setDetailColourSearch('')}
                      placeholder="Filter by colour (e.g. Black, Pink)..."
                    />
                  </div>
                </div>
                {(() => {
                  const sq = detailSizeSearch.trim().toLowerCase();
                  const cq = detailColourSearch.trim().toLowerCase();
                  const filtered = (detailProduct.variants || []).filter((v) => {
                    const sizeMatch = !sq || String(v.size || '').toLowerCase().includes(sq);
                    const colourMatch = !cq || String(v.colour || '').toLowerCase().includes(cq);
                    return sizeMatch && colourMatch;
                  });

                  if (filtered.length === 0) {
                    return (
                      <div className="px-4 py-8 text-center text-xs text-[var(--text-muted)]">
                        No matching size/colour variants found.
                      </div>
                    );
                  }

                  const groupedByColour = new Map();
                  for (const v of filtered) {
                    const colourKey = v.colour || 'Default';
                    if (!groupedByColour.has(colourKey)) {
                      groupedByColour.set(colourKey, []);
                    }
                    groupedByColour.get(colourKey).push(v);
                  }

                  const sortedColours = Array.from(groupedByColour.keys()).sort((a, b) =>
                    String(a).localeCompare(String(b), undefined, { sensitivity: 'base' })
                  );

                  const compareSizes = (a, b) => {
                    const na = Number(a.size);
                    const nb = Number(b.size);
                    if (Number.isFinite(na) && Number.isFinite(nb)) {
                      return na - nb;
                    }
                    return String(a.size || '').localeCompare(String(b.size || ''), undefined, {
                      numeric: true,
                      sensitivity: 'base',
                    });
                  };

                  return (
                    <div className="divide-y divide-[var(--border-color)]">
                      {sortedColours.map((colourName) => {
                        const colourVariants = [...groupedByColour.get(colourName)].sort(compareSizes);
                        const colourHex = colourVariants[0]?.colour_hex || getColourHex(colourName);
                        const groupTotalStock = colourVariants.reduce(
                          (sum, v) => sum + Number(v.current_stock || 0),
                          0
                        );

                        return (
                          <div key={colourName} className="bg-[var(--bg-surface)]">
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-[var(--border-color)] bg-[var(--bg-subtle)]/60 px-4 py-2">
                              <div className="flex items-center gap-2">
                                <span
                                  className="h-3 w-3 rounded-full border border-slate-400/50"
                                  style={{ backgroundColor: colourHex }}
                                />
                                <span className="text-xs font-semibold text-[var(--text-primary)]">
                                  {colourName}
                                </span>
                              </div>
                              <span className="text-[11px] font-medium tabular-nums text-[var(--text-muted)]">
                                {colourVariants.length} {colourVariants.length === 1 ? 'size' : 'sizes'} · Total:{' '}
                                <span className="text-[var(--text-primary)]">
                                  {formatQuantity(groupTotalStock)} {detailProduct.unit_short_name}
                                </span>
                              </span>
                            </div>
                            <Table
                              className="rounded-none border-0"
                              columns={[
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
                                { key: 'variant_sku', header: 'Variant SKU', render: (v) => v.variant_sku || '—' },
                                {
                                  key: 'barcode',
                                  header: 'Barcode',
                                  render: (v) => (
                                    <span className="font-mono text-[11px]">{v.barcode || '—'}</span>
                                  ),
                                },
                                {
                                  key: 'cost_price',
                                  header: 'Cost',
                                  align: 'right',
                                  render: (v) => formatCurrency(v.cost_price ?? detailProduct.cost_price),
                                },
                                {
                                  key: 'selling_price',
                                  header: 'Selling',
                                  align: 'right',
                                  render: (v) => (
                                    <span className="font-medium">
                                      {formatCurrency(v.selling_price ?? detailProduct.selling_price)}
                                    </span>
                                  ),
                                },
                                {
                                  key: 'current_stock',
                                  header: 'Stock',
                                  align: 'right',
                                  render: (v) => (
                                    <span className="font-medium">
                                      {formatQuantity(v.current_stock)} {detailProduct.unit_short_name}
                                    </span>
                                  ),
                                },
                                {
                                  key: 'variant_status',
                                  header: 'Status',
                                  render: (v) => {
                                    const cur = Number(v.current_stock);
                                    const min = Number(v.min_stock_level || detailProduct.min_stock_level || 0);
                                    if (cur <= 0) return <Badge variant="danger">Out</Badge>;
                                    if (min > 0 && cur <= min) return <Badge variant="warning">Low</Badge>;
                                    return <Badge variant="success">OK</Badge>;
                                  },
                                },
                              ]}
                              data={colourVariants}
                            />
                          </div>
                        );
                      })}
                    </div>
                  );
                })()}
              </CardContent>
            </Card>

            <Card>
              <CardContent className="p-0">
                <div className="border-b border-[var(--border-color)] px-4 py-2.5 text-xs font-semibold text-[var(--text-primary)]">
                  Product Price History
                </div>
                <Table
                  className="rounded-none border-0"
                  emptyMessage="No price changes recorded yet."
                  columns={[
                    {
                      key: 'created_at',
                      header: 'Date/Time',
                      render: (h) => formatDateTime(h.created_at),
                    },
                    {
                      key: 'scope',
                      header: 'Scope',
                      render: (h) =>
                        h.variant_size
                          ? `${h.variant_size} · ${h.variant_colour}`
                          : 'Base Product',
                    },
                    {
                      key: 'cost',
                      header: 'Purchase Price',
                      align: 'right',
                      render: (h) =>
                        h.previous_cost_price !== null
                          ? `${formatCurrency(h.previous_cost_price)} → ${formatCurrency(h.new_cost_price)}`
                          : formatCurrency(h.new_cost_price),
                    },
                    {
                      key: 'profit',
                      header: 'Markup %',
                      align: 'right',
                      render: (h) =>
                        h.new_profit_percent !== null ? `${Number(h.new_profit_percent).toFixed(2)}%` : '—',
                    },
                    {
                      key: 'selling',
                      header: 'Selling Price',
                      align: 'right',
                      render: (h) =>
                        h.previous_selling_price !== null
                          ? `${formatCurrency(h.previous_selling_price)} → ${formatCurrency(h.new_selling_price)}`
                          : formatCurrency(h.new_selling_price),
                    },
                    {
                      key: 'mode',
                      header: 'Mode',
                      render: (h) =>
                        h.is_manual_override ? (
                          <Badge variant="warning">Override</Badge>
                        ) : (
                          <Badge variant="success">Auto</Badge>
                        ),
                    },
                  ]}
                  data={detailProduct.price_history || []}
                />
              </CardContent>
            </Card>

            <Card>
              <CardContent className="p-0">
                <div className="border-b border-[var(--border-color)] px-4 py-2.5 text-xs font-semibold text-[var(--text-primary)]">
                  Recent Stock Movements
                </div>
                <Table
                  className="rounded-none border-0"
                  emptyMessage="No stock movements recorded for this product."
                  columns={[
                    {
                      key: 'created_at',
                      header: 'Date/Time',
                      render: (h) => formatDateTime(h.created_at),
                    },
                    {
                      key: 'variant',
                      header: 'Variant',
                      render: (m) => formatVariantLabel(m.variant_size, m.variant_colour) || 'Default',
                    },
                    { key: 'movement_type', header: 'Type' },
                    {
                      key: 'quantity_change',
                      header: 'Change',
                      align: 'right',
                      render: (m) => formatQuantity(m.quantity_change),
                    },
                    {
                      key: 'balance_after',
                      header: 'Balance',
                      align: 'right',
                      render: (m) => formatQuantity(m.balance_after),
                    },
                    { key: 'notes', header: 'Notes', render: (m) => m.notes || '—' },
                  ]}
                  data={detailProduct.recent_movements || []}
                />
              </CardContent>
            </Card>
          </div>
        )}
      </Modal>

      {/* Duplicate Product Modal */}
      <Modal
        open={dupOpen}
        onClose={() => setDupOpen(false)}
        title="Duplicate Product"
        size="sm"
        footer={
          <>
            <Button variant="outline" size="sm" onClick={() => setDupOpen(false)}>
              Cancel
            </Button>
            <Button type="submit" form="duplicate-product-form" size="sm" loading={dupSaving}>
              <Copy className="h-3.5 w-3.5" />
              Create Duplicate
            </Button>
          </>
        }
      >
        <form id="duplicate-product-form" onSubmit={handleDuplicateSubmit} className="space-y-4">
          {dupError && (
            <p className="rounded-md bg-rose-50 px-3 py-2 text-xs text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
              {dupError}
            </p>
          )}
          <Input
            label="New Product Name"
            required
            value={dupName}
            onChange={(e) => setDupName(e.target.value)}
          />
          <Input
            label="New SKU / Code"
            required
            value={dupSku}
            onChange={(e) => setDupSku(e.target.value)}
          />
          <div className="space-y-2 pt-1">
            <Checkbox
              label="Copy Size & Colour variant configuration"
              checked={dupCopyVariants}
              onChange={(e) => setDupCopyVariants(e.target.checked)}
            />
            <Checkbox
              label="Copy current stock as opening stock"
              checked={dupCopyStock}
              onChange={(e) => setDupCopyStock(e.target.checked)}
            />
          </div>
          <p className="text-[11px] text-[var(--text-muted)]">
            Purchase history, invoices, returns, documents, and price history are not copied.
          </p>
        </form>
      </Modal>

      {/* Variant Price Editor Modal */}
      <Modal
        open={variantPriceEditorOpen}
        onClose={() => setVariantPriceEditorOpen(false)}
        title="Variant Price Editor (Size & Colour)"
        size="xl"
        footer={
          <div className="flex w-full items-center justify-between gap-2">
            <Button
              type="button"
              variant="ghost"
              size="sm"
              onClick={() => setVariantPriceMap({})}
            >
              <RotateCcw className="h-3.5 w-3.5" />
              Reset All to Common Pricing
            </Button>
            <Button type="button" size="sm" onClick={() => setVariantPriceEditorOpen(false)}>
              Done
            </Button>
          </div>
        }
      >
        <div className="space-y-3">
          <div className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/40 px-3 py-2 text-xs">
            <span>
              <strong>Common Pricing:</strong> Purchase {formatCurrency(baseCostPrice || 0)} · Markup{' '}
              {Number(baseProfitPercent ?? 7)}% · Selling {formatCurrency(baseSellingPrice || 0)}
            </span>
            <span className="text-[var(--text-muted)]">
              Leave fields blank to inherit common or price-jumping pricing.
            </span>
          </div>

          {/* Price Jumping Section */}
          <div className="space-y-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/25 p-3 text-xs">
            <div className="flex flex-wrap items-center justify-between gap-2">
              <div>
                <p className="font-semibold text-[var(--text-primary)]">Price Jumping (Size-Based Selling Price)</p>
                <p className="text-[11px] text-[var(--text-muted)]">
                  Automatically increases selling price per size step across all colours without changing purchase price.
                </p>
              </div>
              <Checkbox
                label="Enable Price Jumping"
                checked={priceJumpEnabled}
                onChange={(e) => {
                  const checked = e.target.checked;
                  setPriceJumpEnabled(checked);
                  if (checked) {
                    setVaryPriceByVariant(true);
                    if (priceJumpBasePrice === '' && baseSellingPrice !== undefined && baseSellingPrice !== '') {
                      setPriceJumpBasePrice(String(baseSellingPrice));
                    }
                    if (priceJumpStep === '') {
                      setPriceJumpStep('40');
                    }
                  }
                }}
              />
            </div>

            {priceJumpEnabled && (
              <div className="space-y-3 border-t border-[var(--border-color)] pt-3">
                <div className="grid gap-3 sm:grid-cols-3">
                  <div className="rounded-md border border-[var(--border-color)] bg-[var(--bg-surface)] px-3 py-2">
                    <span className="text-[11px] text-[var(--text-muted)]">Base Size (Lowest Selected)</span>
                    <p className="mt-0.5 text-sm font-semibold text-[var(--text-primary)]">
                      {orderedSelectedSizes[0] || '—'}
                    </p>
                  </div>
                  <Input
                    label="Base Selling Price (₹)"
                    type="number"
                    min="0"
                    step="0.01"
                    placeholder={String(baseSellingPrice || '0.00')}
                    value={priceJumpBasePrice}
                    onChange={(e) => setPriceJumpBasePrice(e.target.value)}
                  />
                  <Input
                    label="Price Increase per Size (₹)"
                    type="number"
                    min="0"
                    step="0.01"
                    placeholder="40"
                    value={priceJumpStep}
                    onChange={(e) => setPriceJumpStep(e.target.value)}
                  />
                </div>

                {priceJumpPreview.length > 0 && (
                  <div>
                    <p className="mb-1.5 text-[11px] font-medium text-[var(--text-secondary)]">
                      Live Size Price Preview:
                    </p>
                    <div className="flex flex-wrap gap-1.5">
                      {priceJumpPreview.map((row) => (
                        <span
                          key={row.size}
                          className="inline-flex items-center gap-1 rounded-md border border-[var(--border-color)] bg-[var(--bg-surface)] px-2 py-1 text-[11px] tabular-nums"
                        >
                          <strong className="text-[var(--text-primary)]">{row.size}</strong>
                          <span className="text-[var(--text-muted)]">→</span>
                          <span className="font-semibold text-emerald-700 dark:text-emerald-400">
                            {formatCurrency(row.sellingPrice)}
                          </span>
                        </span>
                      ))}
                    </div>
                  </div>
                )}
              </div>
            )}
          </div>

          <div className="max-h-[45vh] overflow-auto rounded-lg border border-[var(--border-color)]">
            <table className="w-full border-collapse text-xs">
              <thead className="sticky top-0 bg-[var(--bg-subtle)]">
                <tr>
                  <th className="border-b border-[var(--border-color)] px-3 py-2 text-left font-semibold">Size</th>
                  <th className="border-b border-[var(--border-color)] px-3 py-2 text-left font-semibold">Colour</th>
                  <th className="border-b border-[var(--border-color)] px-3 py-2 text-right font-semibold">Purchase (₹)</th>
                  <th className="border-b border-[var(--border-color)] px-3 py-2 text-right font-semibold">Markup (%)</th>
                  <th className="border-b border-[var(--border-color)] px-3 py-2 text-right font-semibold">Selling (₹)</th>
                  <th className="border-b border-[var(--border-color)] px-3 py-2 text-center font-semibold">Mode</th>
                  <th className="border-b border-[var(--border-color)] px-3 py-2 text-right font-semibold">Reset</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[var(--border-color)]">
                {orderedSelectedSizes.flatMap((sz) =>
                  selectedColours.map((col) => {
                    const key = `${sz}||${col}`;
                    const vp = variantPriceMap[key] || {};
                    const jumpSell = priceJumpEnabled ? priceJumpBySize.get(sz) : null;
                    const isManualSellOverride = Boolean(
                      vp.is_selling_price_overridden &&
                        vp.selling_price !== undefined &&
                        String(vp.selling_price).trim() !== ''
                    );
                    const isCustom =
                      (vp.cost_price !== undefined && String(vp.cost_price).trim() !== '') ||
                      isManualSellOverride ||
                      (!priceJumpEnabled && vp.selling_price !== undefined && String(vp.selling_price).trim() !== '');
                    return (
                      <tr key={key} className="hover:bg-[var(--bg-hover)]/40">
                        <td className="px-3 py-2 font-semibold">{sz}</td>
                        <td className="px-3 py-2">
                          <span className="inline-flex items-center gap-1.5">
                            <span
                              className="h-2.5 w-2.5 rounded-full border border-slate-400/50"
                              style={{ backgroundColor: getColourHex(col) }}
                            />
                            {col}
                          </span>
                        </td>
                        <td className="px-3 py-1.5 text-right">
                          <input
                            type="number"
                            min="0"
                            step="0.01"
                            placeholder={String(baseCostPrice || '0.00')}
                            value={vp.cost_price ?? ''}
                            onChange={(e) => {
                              const newCost = e.target.value;
                              setVariantPriceMap((prev) => {
                                const cur = prev[key] || {};
                                const pct =
                                  cur.profit_percent !== undefined && cur.profit_percent !== ''
                                    ? cur.profit_percent
                                    : (baseProfitPercent ?? 7);
                                const nextSell =
                                  !cur.is_selling_price_overridden && newCost !== ''
                                    ? calcSellingFromMarkup(newCost, pct)
                                    : cur.selling_price;
                                return {
                                  ...prev,
                                  [key]: { ...cur, cost_price: newCost, selling_price: nextSell },
                                };
                              });
                            }}
                            className="h-8 w-24 rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-right text-xs tabular-nums"
                          />
                        </td>
                        <td className="px-3 py-1.5 text-right">
                          <input
                            type="number"
                            min="0"
                            max="1000"
                            step="0.01"
                            placeholder={String(baseProfitPercent ?? 7)}
                            value={vp.profit_percent ?? ''}
                            onChange={(e) => {
                              const newPct = e.target.value;
                              setVariantPriceMap((prev) => {
                                const cur = prev[key] || {};
                                const effectiveCost =
                                  cur.cost_price !== undefined && cur.cost_price !== ''
                                    ? cur.cost_price
                                    : (baseCostPrice || 0);
                                const nextSell =
                                  !cur.is_selling_price_overridden && newPct !== ''
                                    ? calcSellingFromMarkup(effectiveCost, newPct)
                                    : cur.selling_price;
                                return {
                                  ...prev,
                                  [key]: {
                                    ...cur,
                                    cost_price: cur.cost_price ?? String(effectiveCost),
                                    profit_percent: newPct,
                                    selling_price: nextSell,
                                  },
                                };
                              });
                            }}
                            className="h-8 w-20 rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-right text-xs tabular-nums"
                          />
                        </td>
                        <td className="px-3 py-1.5 text-right">
                          <input
                            type="number"
                            min="0"
                            step="0.01"
                            placeholder={jumpSell || String(baseSellingPrice || '0.00')}
                            value={
                              isManualSellOverride
                                ? (vp.selling_price ?? '')
                                : priceJumpEnabled
                                  ? ''
                                  : (vp.selling_price ?? '')
                            }
                            onChange={(e) =>
                              setVariantPriceMap((prev) => ({
                                ...prev,
                                [key]: {
                                  ...(prev[key] || {}),
                                  cost_price:
                                    prev[key]?.cost_price !== undefined && prev[key]?.cost_price !== ''
                                      ? prev[key].cost_price
                                      : String(baseCostPrice || 0),
                                  selling_price: e.target.value,
                                  is_selling_price_overridden: e.target.value.trim() !== '',
                                },
                              }))
                            }
                            className="h-8 w-24 rounded border border-[var(--border-strong)] bg-[var(--bg-surface)] px-2 text-right text-xs font-semibold tabular-nums"
                          />
                        </td>
                        <td className="px-3 py-1.5 text-center">
                          {isCustom ? (
                            <Badge variant="info">Custom</Badge>
                          ) : priceJumpEnabled && jumpSell ? (
                            <Badge variant="success">Jump</Badge>
                          ) : (
                            <Badge variant="neutral">Common</Badge>
                          )}
                        </td>
                        <td className="px-3 py-1.5 text-right">
                          {isCustom && (
                            <Button
                              type="button"
                              variant="ghost"
                              size="sm"
                              className="h-7 px-2 text-[11px]"
                              onClick={() =>
                                setVariantPriceMap((prev) => {
                                  const next = { ...prev };
                                  delete next[key];
                                  return next;
                                })
                              }
                            >
                              Reset
                            </Button>
                          )}
                        </td>
                      </tr>
                    );
                  })
                )}
              </tbody>
            </table>
          </div>
        </div>
      </Modal>

      {/* Permanent Product Deletion Confirmation Modal */}
      <Modal
        open={Boolean(deleteTarget)}
        onClose={() => {
          if (!deleting) setDeleteTarget(null);
        }}
        title="Delete Product Permanently?"
        description="This action permanently removes the product, its variants, and unused product images."
        size="md"
        footer={
          <>
            <Button
              type="button"
              variant="outline"
              size="sm"
              disabled={deleting}
              onClick={() => setDeleteTarget(null)}
            >
              Cancel
            </Button>
            <Button
              type="submit"
              form="delete-product-form"
              variant="danger"
              size="sm"
              loading={deleting}
              disabled={
                !deleteTarget ||
                deleteConfirmName.trim() !== String(deleteTarget.name || '').trim()
              }
            >
              <Trash2 className="h-3.5 w-3.5" />
              Delete Product
            </Button>
          </>
        }
      >
        {deleteTarget && (
          <form id="delete-product-form" onSubmit={handleConfirmDelete} className="space-y-4">
            <div className="grid gap-3 rounded-lg border border-[var(--border-color)] bg-[var(--bg-subtle)]/40 p-3.5 text-xs sm:grid-cols-2">
              <div>
                <span className="text-[var(--text-muted)]">Product Name</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">{deleteTarget.name}</p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">SKU</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">{deleteTarget.sku}</p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Associated Variants</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {(deleteTarget.variants || []).length}
                </p>
              </div>
              <div>
                <span className="text-[var(--text-muted)]">Total Stock</span>
                <p className="mt-0.5 font-semibold text-[var(--text-primary)]">
                  {formatQuantity(deleteTarget.current_stock)} {deleteTarget.unit_short_name}
                </p>
              </div>
            </div>

            <div className="rounded-md border border-rose-300 bg-rose-50 px-3 py-2.5 text-xs text-rose-800 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-200">
              <p className="font-semibold">Warning: Permanent deletion cannot be undone.</p>
              <p className="mt-0.5">
                Products referenced by invoices, purchases, returns, or inventory adjustments cannot be deleted and should be disabled instead.
              </p>
            </div>

            {deleteError && (
              <div className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2.5 text-xs text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-200">
                {deleteError}
              </div>
            )}

            <Input
              label={`Type "${deleteTarget.name}" to confirm`}
              placeholder={deleteTarget.name}
              value={deleteConfirmName}
              disabled={deleting}
              onChange={(e) => setDeleteConfirmName(e.target.value)}
              required
            />
          </form>
        )}
      </Modal>

      <BarcodeLabelModal
        open={a4SheetOpen}
        onClose={() => setA4SheetOpen(false)}
        product={null}
      />
    </div>
  );
}
