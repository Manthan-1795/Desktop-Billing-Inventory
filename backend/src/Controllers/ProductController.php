<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\BadRequestException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Services\JsonResponse;
use App\Services\ProductService;
use App\Validators\Validator;

final class ProductController
{
    private ProductService $service;

    public function __construct(?ProductService $service = null)
    {
        $this->service = $service ?? new ProductService();
    }

    public function index(Request $request): void
    {
        $query = Validator::validate($request->allQuery(), [
            'page' => 'nullable|integer|min_value:1',
            'per_page' => 'nullable|integer|min_value:1|max_value:100',
            'search' => 'nullable|string|max:120',
            'category_id' => 'nullable|integer|min_value:1',
            'stock_status' => 'nullable|in:all,in_stock,low_stock,out_of_stock',
            'is_active' => 'nullable|in:all,0,1',
            'sort_by' => 'nullable|in:name,sku,selling_price,current_stock,created_at',
            'sort_dir' => 'nullable|in:asc,desc,ASC,DESC',
        ]);

        $isActive = null;
        if (isset($query['is_active']) && $query['is_active'] !== 'all') {
            $isActive = (int) $query['is_active'];
        }

        $result = $this->service->list([
            'page' => $query['page'] ?? 1,
            'per_page' => $query['per_page'] ?? 15,
            'search' => $query['search'] ?? '',
            'category_id' => $query['category_id'] ?? null,
            'stock_status' => ($query['stock_status'] ?? 'all') === 'all' ? null : $query['stock_status'],
            'is_active' => $isActive,
            'sort_by' => $query['sort_by'] ?? 'name',
            'sort_dir' => $query['sort_dir'] ?? 'asc',
        ]);

        JsonResponse::success('Products retrieved.', $result);
    }

    public function show(Request $request): void
    {
        $id = (int) $request->param('id');
        $product = $this->service->getDetail($id);
        JsonResponse::success('Product retrieved.', $product);
    }

    public function lookupByBarcode(Request $request): void
    {
        $code = (string) $request->param('code');
        $variant = $this->service->lookupByBarcode($code);
        JsonResponse::success('Barcode variant retrieved.', $variant);
    }

    public function store(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'category_id' => 'required|integer|min_value:1',
            'unit_id' => 'nullable|integer|min_value:1',
            'sku' => 'required|string|min:1|max:64',
            'barcode' => 'nullable|string|max:64',
            'name' => 'required|string|min:1|max:180',
            'description' => 'nullable|string|max:2000',
            'hsn_code' => 'nullable|string|max:20',
            'cost_price' => 'required|decimal:2|min_value:0|max_value:99999999.99',
            'profit_percent' => 'nullable|decimal:2|min_value:0|max_value:1000',
            'selling_price' => 'required|decimal:2|min_value:0|max_value:99999999.99',
            'is_selling_price_overridden' => 'nullable|boolean',
            'price_jump_enabled' => 'nullable|boolean',
            'price_jump_base_price' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'price_jump_step' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'mrp' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'gst_rate' => 'nullable|decimal:2|min_value:0|max_value:100',
            'is_tax_inclusive' => 'nullable|boolean',
            'tax_type' => 'nullable|in:taxable,exempt,zero_rated,non_gst',
            'min_stock_level' => 'nullable|integer|min_value:0|max_value:1000000',
            'opening_stock' => 'nullable|integer|min_value:0|max_value:1000000',
            'is_active' => 'nullable|boolean',
            'variants' => 'nullable|array',
        ]);

        $actor = AuthMiddleware::requireAuth($request)['username'] ?? null;
        $created = $this->service->create($data, $actor !== null ? (string) $actor : null);
        JsonResponse::success('Product created successfully.', $created, 201);
    }

    public function update(Request $request): void
    {
        $id = (int) $request->param('id');
        $data = Validator::validate($request->all(), [
            'category_id' => 'required|integer|min_value:1',
            'unit_id' => 'nullable|integer|min_value:1',
            'sku' => 'required|string|min:1|max:64',
            'barcode' => 'nullable|string|max:64',
            'name' => 'required|string|min:1|max:180',
            'description' => 'nullable|string|max:2000',
            'hsn_code' => 'nullable|string|max:20',
            'cost_price' => 'required|decimal:2|min_value:0|max_value:99999999.99',
            'profit_percent' => 'nullable|decimal:2|min_value:0|max_value:1000',
            'selling_price' => 'required|decimal:2|min_value:0|max_value:99999999.99',
            'is_selling_price_overridden' => 'nullable|boolean',
            'price_jump_enabled' => 'nullable|boolean',
            'price_jump_base_price' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'price_jump_step' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'mrp' => 'nullable|decimal:2|min_value:0|max_value:99999999.99',
            'gst_rate' => 'nullable|decimal:2|min_value:0|max_value:100',
            'is_tax_inclusive' => 'nullable|boolean',
            'tax_type' => 'nullable|in:taxable,exempt,zero_rated,non_gst',
            'min_stock_level' => 'nullable|integer|min_value:0|max_value:1000000',
            'is_active' => 'nullable|boolean',
            'variants' => 'nullable|array',
        ]);

        $actor = AuthMiddleware::requireAuth($request)['username'] ?? null;
        $updated = $this->service->update($id, $data, $actor !== null ? (string) $actor : null);
        JsonResponse::success('Product updated successfully.', $updated);
    }

    public function updateStatus(Request $request): void
    {
        $id = (int) $request->param('id');
        $data = Validator::validate($request->all(), [
            'is_active' => 'required|boolean',
        ]);

        $updated = $this->service->setStatus($id, (bool) $data['is_active']);
        JsonResponse::success('Product status updated.', $updated);
    }

    public function uploadImage(Request $request): void
    {
        $id = (int) $request->param('id');
        if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
            throw new ValidationException(['image' => ['Product image file is required.']]);
        }

        $file = $_FILES['image'];
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ValidationException(['image' => ['Product image must not exceed 5 MB.']]);
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new BadRequestException('Product image upload failed.');
        }

        $updated = $this->service->uploadImage(
            $id,
            (string) ($file['tmp_name'] ?? ''),
            (int) ($file['size'] ?? 0),
            true
        );
        JsonResponse::success('Product image uploaded successfully.', $updated);
    }

    public function getImage(Request $request): void
    {
        $id = (int) $request->param('id');
        $resolved = $this->service->resolveImageFilePath($id);
        if (!headers_sent()) {
            header('Content-Type: ' . $resolved['mime']);
            header('Cache-Control: private, max-age=300');
        }
        readfile($resolved['path']);
    }

    public function deleteImage(Request $request): void
    {
        $id = (int) $request->param('id');
        $updated = $this->service->deleteImage($id);
        JsonResponse::success('Product image removed.', $updated);
    }

    public function nextSku(Request $request): void
    {
        $prefix = (string) ($request->query('prefix') ?? 'CL');
        JsonResponse::success('Next SKU generated.', $this->service->generateNextSku($prefix));
    }

    public function duplicate(Request $request): void
    {
        $id = (int) $request->param('id');
        $data = Validator::validate($request->all(), [
            'name' => 'nullable|string|min:1|max:180',
            'sku' => 'nullable|string|min:1|max:64',
            'copy_variants' => 'nullable|boolean',
            'copy_opening_stock' => 'nullable|boolean',
        ]);
        $actor = AuthMiddleware::requireAuth($request)['username'] ?? null;
        $created = $this->service->duplicate($id, $data, $actor !== null ? (string) $actor : null);
        JsonResponse::success('Product duplicated successfully.', $created, 201);
    }

    public function listDocuments(Request $request): void
    {
        $id = (int) $request->param('id');
        JsonResponse::success('Product documents retrieved.', $this->service->listDocuments($id));
    }

    public function uploadDocument(Request $request): void
    {
        $id = (int) $request->param('id');
        if (!isset($_FILES['document']) || !is_array($_FILES['document'])) {
            throw new ValidationException(['document' => ['Document file is required.']]);
        }

        $file = $_FILES['document'];
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ValidationException(['document' => ['Product document must not exceed 10 MB.']]);
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new BadRequestException('Product document upload failed.');
        }

        $category = (string) ($_POST['category'] ?? 'Other');
        $displayName = isset($_POST['display_name']) ? (string) $_POST['display_name'] : null;

        $doc = $this->service->uploadDocument(
            $id,
            (string) ($file['tmp_name'] ?? ''),
            (string) ($file['name'] ?? 'document'),
            (int) ($file['size'] ?? 0),
            $category,
            $displayName,
            true
        );
        JsonResponse::success('Document uploaded successfully.', $doc, 201);
    }

    public function updateDocument(Request $request): void
    {
        $id = (int) $request->param('id');
        $docId = (int) $request->param('docId');
        $data = Validator::validate($request->all(), [
            'display_name' => 'required|string|min:1|max:180',
            'category' => 'required|string|in:Product Catalogue,Fabric Details,Supplier Invoice,Design Reference,Other',
        ]);
        $updated = $this->service->updateDocumentMeta($id, $docId, $data['display_name'], $data['category']);
        JsonResponse::success('Document updated.', $updated);
    }

    public function replaceDocument(Request $request): void
    {
        $id = (int) $request->param('id');
        $docId = (int) $request->param('docId');
        if (!isset($_FILES['document']) || !is_array($_FILES['document'])) {
            throw new ValidationException(['document' => ['Replacement document file is required.']]);
        }
        $file = $_FILES['document'];
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new ValidationException(['document' => ['Product document must not exceed 10 MB.']]);
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new BadRequestException('Product document replacement failed.');
        }

        $updated = $this->service->replaceDocument(
            $id,
            $docId,
            (string) ($file['tmp_name'] ?? ''),
            (string) ($file['name'] ?? 'document'),
            (int) ($file['size'] ?? 0),
            true
        );
        JsonResponse::success('Document replaced successfully.', $updated);
    }

    public function downloadDocument(Request $request): void
    {
        $id = (int) $request->param('id');
        $docId = (int) $request->param('docId');
        $resolved = $this->service->resolveDocumentFilePath($id, $docId);
        $inline = ($request->query('inline') ?? '0') === '1';
        $disposition = $inline ? 'inline' : 'attachment';
        $safeFilename = str_replace(['"', '\\', "\r", "\n"], '_', $resolved['filename']);

        if (!headers_sent()) {
            header('Content-Type: ' . $resolved['mime']);
            header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"');
            header('Content-Length: ' . (string) filesize($resolved['path']));
            header('Cache-Control: private, max-age=300');
        }
        readfile($resolved['path']);
    }

    public function deleteDocument(Request $request): void
    {
        $id = (int) $request->param('id');
        $docId = (int) $request->param('docId');
        $this->service->deleteDocument($id, $docId);
        JsonResponse::success('Document deleted.');
    }

    public function destroy(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $id = (int) $request->param('id');
        $result = $this->service->deleteProduct($id);
        JsonResponse::success('Product permanently deleted.', $result);
    }
}
