<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Database;
use App\Config\Env;
use App\Exceptions\BadRequestException;
use App\Exceptions\NotFoundException;
use App\Exceptions\UnauthorizedException;
use App\Exceptions\ValidationException;
use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Services\BackupService;
use App\Services\ProductService;

Env::load(dirname(__DIR__));

$passed = 0;
$failed = 0;

function assertImg(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'dbi_img_' . uniqid();
mkdir($tmpRoot, 0775, true);
$_ENV['APP_ASSETS_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'assets';
$_ENV['APP_BACKUP_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'backups';
$_ENV['APP_CONFIG_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'config';
$_ENV['APP_SESSION_DIR'] = $tmpRoot . DIRECTORY_SEPARATOR . 'sessions';

$pdo = Database::connect();
$productService = new ProductService();
$backupService = new BackupService();

$catId = (int) $pdo->query("SELECT id FROM categories WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
$unitId = (int) $pdo->query("SELECT id FROM units ORDER BY id ASC LIMIT 1")->fetchColumn();

$createdProductIds = [];
$createdBackupIds = [];

// Create a tiny valid 1x1 PNG file using GD
$pngPath = $tmpRoot . DIRECTORY_SEPARATOR . 'sample.png';
$im = imagecreatetruecolor(4, 4);
imagepng($im, $pngPath);
imagedestroy($im);

// Create a second valid 1x1 JPEG file using GD
$jpgPath = $tmpRoot . DIRECTORY_SEPARATOR . 'replacement.jpg';
$im2 = imagecreatetruecolor(4, 4);
imagejpeg($im2, $jpgPath, 85);
imagedestroy($im2);

// Create an invalid text file masquerading as .jpg
$badPath = $tmpRoot . DIRECTORY_SEPARATOR . 'malicious.jpg';
file_put_contents($badPath, "<?php echo 'not an image'; ?>");

try {
    // 1. Auth protection check on image endpoints
    $unauthBlocked = false;
    try {
        AuthMiddleware::requireAuth(new Request('GET', '/api/v1/products/1/image'));
    } catch (UnauthorizedException) {
        $unauthBlocked = true;
    }
    assertImg($unauthBlocked, 'Unauthenticated product image access rejected with 401');

    // 2. Create product without image
    $suffix = bin2hex(random_bytes(3));
    $prod = $productService->create([
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => 'IMG-TEST-' . $suffix,
        'name' => "Image Test Kurti {$suffix}",
        'cost_price' => '450.00',
        'selling_price' => '899.00',
        'gst_rate' => '5.00',
        'tax_type' => 'taxable',
        'opening_stock' => 5,
    ]);
    $prodId = (int) $prod['id'];
    $createdProductIds[] = $prodId;
    assertImg(($prod['image_path'] ?? null) === null, 'Product created without image has null image_path');

    // 3. Invalid file type rejected
    $invalidRejected = false;
    try {
        $productService->uploadImage($prodId, $badPath, filesize($badPath), false);
    } catch (ValidationException) {
        $invalidRejected = true;
    }
    assertImg($invalidRejected, 'Non-image file masquerading as .jpg rejected with 422');

    // 4. Oversized (> 5 MB) rejected
    $sizeRejected = false;
    try {
        $productService->uploadImage($prodId, $pngPath, (5 * 1024 * 1024) + 1, false);
    } catch (ValidationException) {
        $sizeRejected = true;
    }
    assertImg($sizeRejected, 'Image exceeding 5 MB rejected with 422');

    // 5. Upload valid PNG image
    $withImg = $productService->uploadImage($prodId, $pngPath, filesize($pngPath), false);
    $firstImgName = $withImg['image_path'] ?? '';
    $resolved1 = $productService->resolveImageFilePath($prodId);
    assertImg(
        $firstImgName !== '' && str_ends_with($firstImgName, '.png') && is_file($resolved1['path']) && $resolved1['mime'] === 'image/png',
        'Valid PNG image uploaded to AppData assets/products and resolved safely'
    );

    // 6. Edit product without changing image preserves existing image
    $edited = $productService->update($prodId, [
        'category_id' => $catId,
        'unit_id' => $unitId,
        'sku' => 'IMG-TEST-' . $suffix,
        'name' => "Image Test Kurti Edited {$suffix}",
        'cost_price' => '450.00',
        'selling_price' => '949.00',
        'gst_rate' => '5.00',
        'tax_type' => 'taxable',
    ]);
    assertImg(
        ($edited['image_path'] ?? '') === $firstImgName && is_file($resolved1['path']),
        'Editing product without uploading preserves existing image_path and file'
    );

    // 7. Replace existing image -> updates image_path and removes old file
    $replaced = $productService->uploadImage($prodId, $jpgPath, filesize($jpgPath), false);
    $secondImgName = $replaced['image_path'] ?? '';
    $resolved2 = $productService->resolveImageFilePath($prodId);
    assertImg(
        $secondImgName !== $firstImgName && str_ends_with($secondImgName, '.jpg') && is_file($resolved2['path']) && !is_file($resolved1['path']),
        'Replacing product image stores new file and removes obsolete image file'
    );

    // 8. Backup and restore of product images
    $backup = $backupService->createBackup('imgtest');
    $createdBackupIds[] = $backup['filename'];
    $assetsZip = $_ENV['APP_BACKUP_DIR'] . DIRECTORY_SEPARATOR . $backup['filename'] . '.assets.zip';
    assertImg(is_file($assetsZip), 'Backup creates companion .assets.zip containing product images');
    $sqlPath = $_ENV['APP_BACKUP_DIR'] . DIRECTORY_SEPARATOR . $backup['filename'];
    $preview = $backupService->inspectUploadedBackup($sqlPath, $backup['filename'], $assetsZip);
    assertImg($preview['image_report']['linked'] === 1 && !isset($preview['statements']),
        'Inspection verifies the product link without returning SQL data');
    $withoutZip = $backupService->inspectUploadedBackup($sqlPath, $backup['filename']);
    assertImg(in_array($prodId, $withoutZip['image_report']['missing_product_ids'], true),
        'SQL-only inspection warns even when the image exists on this computer');
    $bundle = $backupService->getPortableBundleBytes($backup['filename']);
    $bundlePath = $tmpRoot . '/bundle.zip';
    file_put_contents($bundlePath, $bundle['bytes']);
    $portable = $backupService->inspectUploadedBackup($bundlePath, 'bundle.zip');
    assertImg($portable['image_report'] === $preview['image_report'], 'Portable and companion ZIP reports agree');

    $zip = new ZipArchive();
    $zip->open($bundlePath);
    $zip->deleteName('assets/products/' . $secondImgName);
    $zip->close();
    $rejected = false;
    try {
        $backupService->inspectUploadedBackup($bundlePath, 'bundle.zip');
    } catch (BadRequestException) {
        $rejected = true;
    }
    assertImg($rejected, 'A missing indexed image is rejected before restore');

    // Reproduce an older SQL dump containing NULL while its ZIP still has the product photo.
    $setPath = $pdo->prepare('UPDATE products SET image_path = ? WHERE id = ?');
    $setPath->execute([null, $prodId]);
    $broken = $backupService->createBackup('unlinked');
    $createdBackupIds[] = $broken['filename'];
    $brokenSql = $_ENV['APP_BACKUP_DIR'] . DIRECTORY_SEPARATOR . $broken['filename'];
    assertImg($broken['image_report']['unmatched'] === 1 && $broken['image_report']['linked'] === 0,
        'Backup warns when a file exists without a database link');
    $rejected = false;
    try {
        $backupService->inspectUploadedBackup($brokenSql, 'wrong.sql', $assetsZip);
    } catch (BadRequestException) {
        $rejected = true;
    }
    assertImg($rejected, 'Mismatched SQL and companion archives are rejected');
    $legacy = $tmpRoot . '/legacy.zip';
    $zip->open($legacy, ZipArchive::CREATE);
    $zip->addFile($resolved2['path'], 'products/' . $secondImgName);
    $zip->close();
    $setPath->execute([$secondImgName, $prodId]);
    $rename = $pdo->prepare('UPDATE products SET name = ? WHERE id = ?');
    $rename->execute(['Unrelated product', $prodId]);
    $refused = $backupService->restoreUploadedBackup($brokenSql, 'old.sql', $legacy);
    $createdBackupIds[] = $refused['pre_restore_backup'];
    assertImg($refused['image_report']['relinked'] === 0 && $productService->getDetail($prodId)['image_path'] === null,
        'The same product ID with a different name is not enough to assign an image');
    $setPath->execute([$secondImgName, $prodId]);
    $repaired = $backupService->restoreUploadedBackup($brokenSql, 'old.sql', $legacy);
    $createdBackupIds[] = $repaired['pre_restore_backup'];
    assertImg($repaired['image_report']['relinked'] === 1 && $repaired['image_report']['unmatched'] === 0
        && $productService->getDetail($prodId)['image_path'] === $secondImgName,
        'Legacy restore reconnects a verified previous link when the exact image is in the archive');

    // Simulate deleted image file on disk before restore
    @unlink($resolved2['path']);
    assertImg(!is_file($resolved2['path']), 'Simulated missing image file removed before restore');

    $restoreRes = $backupService->restoreBackup($backup['filename']);
    $createdBackupIds[] = $restoreRes['pre_restore_backup'];
    assertImg(is_file($resolved2['path']), 'Restoring backup restores product image file to assets/products');

    // 9. Remove image -> clears image_path and deletes file
    $removed = $productService->deleteImage($prodId);
    assertImg(($removed['image_path'] ?? null) === null && !is_file($resolved2['path']), 'Removing product image clears image_path and deletes file');

    $missingAfterDelete = false;
    try {
        $productService->resolveImageFilePath($prodId);
    } catch (NotFoundException) {
        $missingAfterDelete = true;
    }
    assertImg($missingAfterDelete, 'Resolving deleted product image throws 404 NotFoundException');
} finally {
    foreach ($createdProductIds as $id) {
        $pdo->exec("DELETE FROM stock_movements WHERE product_id = {$id}");
        $pdo->exec("DELETE FROM product_variants WHERE product_id = {$id}");
        $pdo->exec("DELETE FROM products WHERE id = {$id}");
    }
    foreach ($createdBackupIds as $bId) {
        try {
            $backupService->deleteBackup($bId);
        } catch (Throwable) {
        }
    }
    if (is_dir($tmpRoot)) {
        $it = new RecursiveDirectoryIterator($tmpRoot, RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($tmpRoot);
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
