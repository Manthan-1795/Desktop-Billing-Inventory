<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Services\BackupService;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class BackupController
{
    private BackupService $service;

    public function __construct(?BackupService $service = null)
    {
        $this->service = $service ?? new BackupService();
    }

    public function history(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        JsonResponse::success('Backup history retrieved.', ['items' => $this->service->listBackups()]);
    }

    public function create(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $backup = $this->service->createBackup('manual');
        JsonResponse::success('Database backup created successfully.', $backup, 201);
    }

    public function download(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $id = (string) $request->param('id');
        $file = $this->service->getBackupFileBytes($id);

        if (!headers_sent()) {
            header('Content-Type: application/sql; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $file['filename'] . '"');
            header('Content-Length: ' . strlen($file['bytes']));
        }
        echo $file['bytes'];
    }

    public function downloadBundle(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $id = (string) $request->param('id');
        $bundle = $this->service->getPortableBundleBytes($id);

        if (!headers_sent()) {
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="' . $bundle['filename'] . '"');
            header('Content-Length: ' . strlen($bundle['bytes']));
        }
        echo $bundle['bytes'];
    }

    public function inspectUpload(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        if (!isset($_FILES['backup_file']) || !is_array($_FILES['backup_file'])) {
            throw new ValidationException(['backup_file' => ['Please select a backup file (.zip or .sql).']]);
        }
        $file = $_FILES['backup_file'];
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            throw new ValidationException(['backup_file' => ['Backup file exceeds the maximum upload size limit.']]);
        }
        if ($errCode !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw new ValidationException(['backup_file' => ['Backup file upload failed.']]);
        }

        $assetsTmp = null;
        if (isset($_FILES['assets_file']) && is_array($_FILES['assets_file']) && ($file['error'] ?? UPLOAD_ERR_OK) === UPLOAD_ERR_OK) {
            if (($_FILES['assets_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !empty($_FILES['assets_file']['tmp_name'])) {
                $assetsTmp = (string) $_FILES['assets_file']['tmp_name'];
            }
        }

        $info = $this->service->inspectUploadedBackup(
            (string) $file['tmp_name'],
            (string) ($file['name'] ?? 'backup.sql'),
            $assetsTmp
        );
        JsonResponse::success('Backup validated successfully.', $info);
    }

    public function restoreUpload(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $confirmRaw = $request->all()['confirm'] ?? $_POST['confirm'] ?? null;
        $confirmed = $confirmRaw === true || $confirmRaw === 1 || $confirmRaw === '1' || $confirmRaw === 'true';
        if (!$confirmed) {
            throw new ValidationException(['confirm' => ['Explicit confirmation is required to restore the database.']]);
        }

        if (!isset($_FILES['backup_file']) || !is_array($_FILES['backup_file'])) {
            throw new ValidationException(['backup_file' => ['Please select a backup file (.zip or .sql).']]);
        }
        $file = $_FILES['backup_file'];
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode === UPLOAD_ERR_INI_SIZE || $errCode === UPLOAD_ERR_FORM_SIZE) {
            throw new ValidationException(['backup_file' => ['Backup file exceeds the maximum upload size limit.']]);
        }
        if ($errCode !== UPLOAD_ERR_OK || empty($file['tmp_name'])) {
            throw new ValidationException(['backup_file' => ['Backup file upload failed.']]);
        }

        $assetsTmp = null;
        if (isset($_FILES['assets_file']) && is_array($_FILES['assets_file'])) {
            if (($_FILES['assets_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !empty($_FILES['assets_file']['tmp_name'])) {
                $assetsTmp = (string) $_FILES['assets_file']['tmp_name'];
            }
        }

        $result = $this->service->restoreUploadedBackup(
            (string) $file['tmp_name'],
            (string) ($file['name'] ?? 'backup.sql'),
            $assetsTmp
        );
        JsonResponse::success('Backup restored successfully.', $result);
    }

    public function restore(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $data = Validator::validate($request->all(), [
            'confirm' => 'required|boolean',
        ]);
        if (!(bool) $data['confirm']) {
            throw new ValidationException(['confirm' => ['Explicit confirmation is required to restore the database.']]);
        }

        $id = (string) $request->param('id');
        $result = $this->service->restoreBackup($id);
        JsonResponse::success('Database restored successfully.', $result);
    }

    public function destroy(Request $request): void
    {
        AuthMiddleware::requireRole($request, ['admin']);
        $id = (string) $request->param('id');
        $this->service->deleteBackup($id);
        JsonResponse::success('Backup deleted successfully.');
    }
}
