<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\BadRequestException;
use App\Exceptions\NotFoundException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Models\SettingsRepository;
use App\Services\JsonResponse;
use App\Validators\Validator;
use finfo;

final class SettingsController
{
    private SettingsRepository $repository;

    public function __construct(?SettingsRepository $repository = null)
    {
        $this->repository = $repository ?? new SettingsRepository();
    }

    public function getCompany(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        JsonResponse::success('Company settings retrieved.', $this->repository->getCompanySettings());
    }

    public function updateCompany(Request $request): void
    {
        $user = AuthMiddleware::requireRole($request, ['admin']);
        $data = Validator::validate($request->all(), [
            'company_name' => 'required|string|min:1|max:150',
            'legal_name' => 'nullable|string|max:180',
            'gstin' => 'nullable|gstin',
            'pan' => 'nullable|string|max:20',
            'state_name' => 'nullable|string|max:100',
            'state_code' => 'nullable|state_code',
            'phone' => 'nullable|phone',
            'email' => 'nullable|email|max:150',
            'website' => 'nullable|string|max:150',
            'address_line1' => 'nullable|string|max:255',
            'address_line2' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'pincode' => 'nullable|string|max:15',
        ]);

        $saved = $this->repository->updateCompanySettings([
            'company_name' => $data['company_name'],
            'legal_name' => $data['legal_name'] ?? null,
            'gstin' => !empty($data['gstin']) ? strtoupper($data['gstin']) : null,
            'pan' => !empty($data['pan']) ? strtoupper($data['pan']) : null,
            'state_name' => $data['state_name'] ?? null,
            'state_code' => $data['state_code'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'website' => $data['website'] ?? null,
            'address_line1' => $data['address_line1'] ?? null,
            'address_line2' => $data['address_line2'] ?? null,
            'city' => $data['city'] ?? null,
            'pincode' => $data['pincode'] ?? null,
        ], (int) $user['id']);

        JsonResponse::success('Company profile updated.', $saved);
    }

    public function uploadLogo(Request $request): void
    {
        $user = AuthMiddleware::requireRole($request, ['admin']);
        if (!isset($_FILES['logo']) || !is_array($_FILES['logo'])) {
            throw new ValidationException(['logo' => ['Logo image file is required.']]);
        }

        $file = $_FILES['logo'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new BadRequestException('Logo upload failed.');
        }

        if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
            throw new ValidationException(['logo' => ['Logo image must not exceed 2 MB.']]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file((string) $file['tmp_name']);
        $extMap = [
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
        ];
        if (!isset($extMap[$mime])) {
            throw new ValidationException(['logo' => ['Only PNG, JPEG, and WebP images are allowed.']]);
        }

        $dir = SettingsRepository::getAssetsDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BadRequestException('Unable to create assets directory.');
        }

        $target = realpath($dir) . DIRECTORY_SEPARATOR . 'company_logo_' . gmdate('YmdHis') . '.' . $extMap[$mime];
        if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
            throw new BadRequestException('Unable to save uploaded logo.');
        }

        $this->repository->updateLogoPath($target, (int) $user['id']);
        JsonResponse::success('Company logo uploaded.', ['has_logo' => true]);
    }

    public function getLogo(Request $request): void
    {
        $path = $this->repository->getRawLogoPath();
        if ($path === null) {
            throw new NotFoundException('Company logo not found.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path) ?: 'image/png';
        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Cache-Control: private, max-age=300');
        }
        readfile($path);
    }

    public function getInvoice(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        JsonResponse::success('Invoice settings retrieved.', $this->repository->getInvoiceSettings());
    }

    public function updateInvoice(Request $request): void
    {
        $user = AuthMiddleware::requireRole($request, ['admin']);
        $data = Validator::validate($request->all(), [
            'invoice_prefix' => 'required|string|min:1|max:20',
            'purchase_prefix' => 'required|string|min:1|max:20',
            'sales_return_prefix' => 'required|string|min:1|max:20',
            'purchase_return_prefix' => 'required|string|min:1|max:20',
            'number_padding' => 'required|integer|min_value:2|max_value:10',
            'default_tax_inclusive' => 'nullable|boolean',
            'default_payment_terms' => 'nullable|string|max:120',
            'terms_and_conditions' => 'nullable|string|max:2000',
            'footer_note' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:120',
            'bank_account_number' => 'nullable|string|max:50',
            'bank_ifsc' => 'nullable|string|max:20',
            'upi_id' => 'nullable|string|max:100',
        ]);

        $saved = $this->repository->updateInvoiceSettings([
            'invoice_prefix' => $data['invoice_prefix'],
            'purchase_prefix' => $data['purchase_prefix'],
            'sales_return_prefix' => $data['sales_return_prefix'],
            'purchase_return_prefix' => $data['purchase_return_prefix'],
            'number_padding' => (int) $data['number_padding'],
            'default_tax_inclusive' => (bool) ($data['default_tax_inclusive'] ?? false) ? 1 : 0,
            'default_payment_terms' => $data['default_payment_terms'] ?? null,
            'terms_and_conditions' => $data['terms_and_conditions'] ?? null,
            'footer_note' => $data['footer_note'] ?? null,
            'bank_name' => $data['bank_name'] ?? null,
            'bank_account_number' => $data['bank_account_number'] ?? null,
            'bank_ifsc' => $data['bank_ifsc'] ?? null,
            'upi_id' => $data['upi_id'] ?? null,
        ], (int) $user['id']);

        JsonResponse::success('Invoice settings updated.', $saved);
    }

    public function getApplication(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        JsonResponse::success('Application preferences retrieved.', $this->repository->getApplicationPreferences());
    }

    public function updateApplication(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $data = Validator::validate($request->all(), [
            'currency_code' => 'required|in:INR,USD,EUR,GBP',
            'currency_symbol' => 'required|string|min:1|max:5',
            'date_format' => 'required|in:DD MMM YYYY,YYYY-MM-DD,DD/MM/YYYY',
            'default_page_size' => 'required|integer|min_value:10|max_value:100',
            'low_stock_alert_enabled' => 'required|boolean',
        ]);

        $saved = $this->repository->saveApplicationPreferences([
            'currency_code' => $data['currency_code'],
            'currency_symbol' => $data['currency_symbol'],
            'date_format' => $data['date_format'],
            'default_page_size' => (int) $data['default_page_size'],
            'low_stock_alert_enabled' => (bool) $data['low_stock_alert_enabled'],
        ]);

        JsonResponse::success('Application preferences saved.', $saved);
    }
}
