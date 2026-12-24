import { useEffect, useState } from 'react';
import { Package } from 'lucide-react';
import { apiClient } from '../../services/api';

const imageBlobCache = new Map();

export function clearProductImageCache() {
  for (const url of imageBlobCache.values()) URL.revokeObjectURL(url);
  imageBlobCache.clear();
}

const SIZE_CLASSES = {
  xs: 'h-8 w-8 rounded-md',
  sm: 'h-10 w-10 rounded-lg',
  md: 'h-12 w-12 rounded-lg',
  lg: 'h-20 w-20 rounded-xl',
  xl: 'h-24 w-24 rounded-xl',
};

const ICON_CLASSES = {
  xs: 'h-4 w-4',
  sm: 'h-4 w-4',
  md: 'h-5 w-5',
  lg: 'h-7 w-7',
  xl: 'h-8 w-8',
};

export function invalidateProductImageCache(productId) {
  const prefix = `${productId}:`;
  for (const key of Array.from(imageBlobCache.keys())) {
    if (key.startsWith(prefix)) {
      const url = imageBlobCache.get(key);
      if (url) {
        URL.revokeObjectURL(url);
      }
      imageBlobCache.delete(key);
    }
  }
}

export function ProductThumbnail({
  productId,
  imagePath,
  name = 'Product',
  size = 'md',
  previewUrl = null,
  className = '',
}) {
  const cacheKey = productId && imagePath ? `${productId}:${imagePath}` : null;
  const [blobUrl, setBlobUrl] = useState(() =>
    cacheKey ? imageBlobCache.get(cacheKey) || null : null
  );
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    setFailed(false);
    if (previewUrl || !cacheKey) {
      setBlobUrl(null);
      return;
    }

    const cached = imageBlobCache.get(cacheKey);
    if (cached) {
      setBlobUrl(cached);
      return;
    }

    let active = true;
    apiClient
      .get(`/v1/products/${productId}/image`, { responseType: 'blob' })
      .then((res) => {
        if (!active) return;
        const url = URL.createObjectURL(res.data);
        imageBlobCache.set(cacheKey, url);
        setBlobUrl(url);
      })
      .catch(() => {
        if (active) setFailed(true);
      });

    return () => {
      active = false;
    };
  }, [cacheKey, productId, previewUrl]);

  const src = previewUrl || (!failed ? blobUrl : null);
  const sizeCls = SIZE_CLASSES[size] || SIZE_CLASSES.md;
  const iconCls = ICON_CLASSES[size] || ICON_CLASSES.md;

  return (
    <div
      className={`relative flex shrink-0 items-center justify-center overflow-hidden border border-[var(--border-color)] bg-[var(--bg-subtle)] text-[var(--text-muted)] ${sizeCls} ${className}`}
    >
      {src ? (
        <img
          src={src}
          alt={name}
          onError={() => setFailed(true)}
          className="h-full w-full object-cover"
        />
      ) : (
        <Package className={iconCls} aria-hidden="true" />
      )}
    </div>
  );
}
