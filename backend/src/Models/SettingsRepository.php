<?php

declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use App\Config\Env;
use PDO;

final class SettingsRepository extends BaseRepository
{
    public static function getConfigDirectory(): string
    {
        $configured = trim(Env::get('APP_CONFIG_DIR', ''));
        if ($configured !== '') {
            return $configured;
        }
        $appData = getenv('APPDATA');
        if (is_string($appData) && $appData !== '') {
            return rtrim($appData, '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'config';
        }
        return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'config';
    }

    public static function getAssetsDirectory(): string
    {
        $configured = trim(Env::get('APP_ASSETS_DIR', ''));
        if ($configured !== '') {
            return $configured;
        }
        $appData = getenv('APPDATA');
        if (is_string($appData) && $appData !== '') {
            return rtrim($appData, '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'assets';
        }
        return rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'DesktopBillingInventory' . DIRECTORY_SEPARATOR . 'assets';
    }

    public function getCompanySettings(): array
    {
        $row = $this->fetchOne('SELECT * FROM company_settings LIMIT 1') ?? [];
        $logoPath = $row['logo_path'] ?? null;
        unset($row['logo_path']);
        $row['has_logo'] = is_string($logoPath) && $logoPath !== '' && is_file($logoPath);
        return $row;
    }

    public function getRawLogoPath(): ?string
    {
        $row = $this->fetchOne('SELECT logo_path FROM company_settings LIMIT 1');
        $path = $row['logo_path'] ?? null;
        return is_string($path) && $path !== '' && is_file($path) ? $path : null;
    }

    public function updateCompanySettings(array $data, int $userId): array
    {
        $userId = $this->resolveUpdatedBy($userId);
        $existing = $this->fetchOne('SELECT id FROM company_settings LIMIT 1');
        if ($existing === null) {
            $this->execute(
                'INSERT INTO company_settings (company_name, legal_name, gstin, pan, state_name, state_code, phone, email, website, address_line1, address_line2, city, pincode, updated_by)
                 VALUES (:company_name, :legal_name, :gstin, :pan, :state_name, :state_code, :phone, :email, :website, :address_line1, :address_line2, :city, :pincode, :updated_by)',
                array_merge($data, ['updated_by' => $userId])
            );
        } else {
            $this->execute(
                'UPDATE company_settings SET
                    company_name = :company_name,
                    legal_name = :legal_name,
                    gstin = :gstin,
                    pan = :pan,
                    state_name = :state_name,
                    state_code = :state_code,
                    phone = :phone,
                    email = :email,
                    website = :website,
                    address_line1 = :address_line1,
                    address_line2 = :address_line2,
                    city = :city,
                    pincode = :pincode,
                    updated_by = :updated_by
                 WHERE id = :id',
                array_merge($data, ['id' => (int) $existing['id'], 'updated_by' => $userId])
            );
        }

        return $this->getCompanySettings();
    }

    public function updateLogoPath(string $path, int $userId): void
    {
        $userId = $this->resolveUpdatedBy($userId);
        $existing = $this->fetchOne('SELECT id FROM company_settings LIMIT 1');
        if ($existing !== null) {
            $this->execute(
                'UPDATE company_settings SET logo_path = :logo_path, updated_by = :updated_by WHERE id = :id',
                ['id' => (int) $existing['id'], 'logo_path' => $path, 'updated_by' => $userId]
            );
        }
    }

    public function getInvoiceSettings(): array
    {
        return $this->fetchOne('SELECT * FROM invoice_settings LIMIT 1') ?? [];
    }

    public function updateInvoiceSettings(array $data, int $userId): array
    {
        $userId = $this->resolveUpdatedBy($userId);
        return Database::transaction(function (PDO $pdo) use ($data, $userId): array {
            $existing = $this->fetchOne('SELECT * FROM invoice_settings LIMIT 1 FOR UPDATE');
            if ($existing === null) {
                $this->execute(
                    'INSERT INTO invoice_settings (
                        invoice_prefix, purchase_prefix, sales_return_prefix, purchase_return_prefix,
                        number_padding, default_tax_inclusive, default_payment_terms, terms_and_conditions,
                        footer_note, bank_name, bank_account_number, bank_ifsc, upi_id, updated_by
                     ) VALUES (
                        :invoice_prefix, :purchase_prefix, :sales_return_prefix, :purchase_return_prefix,
                        :number_padding, :default_tax_inclusive, :default_payment_terms, :terms_and_conditions,
                        :footer_note, :bank_name, :bank_account_number, :bank_ifsc, :upi_id, :updated_by
                     )',
                    array_merge($data, ['updated_by' => $userId])
                );
            } else {
                // Never reset next_*_number counters when updating presentation/prefix settings
                $this->execute(
                    'UPDATE invoice_settings SET
                        invoice_prefix = :invoice_prefix,
                        purchase_prefix = :purchase_prefix,
                        sales_return_prefix = :sales_return_prefix,
                        purchase_return_prefix = :purchase_return_prefix,
                        number_padding = :number_padding,
                        default_tax_inclusive = :default_tax_inclusive,
                        default_payment_terms = :default_payment_terms,
                        terms_and_conditions = :terms_and_conditions,
                        footer_note = :footer_note,
                        bank_name = :bank_name,
                        bank_account_number = :bank_account_number,
                        bank_ifsc = :bank_ifsc,
                        upi_id = :upi_id,
                        updated_by = :updated_by
                     WHERE id = :id',
                    array_merge($data, ['id' => (int) $existing['id'], 'updated_by' => $userId])
                );
            }
            return $this->getInvoiceSettings();
        });
    }

    private function resolveUpdatedBy(?int $userId): ?int
    {
        if ($userId === null || $userId <= 0) {
            return null;
        }
        $row = $this->fetchOne('SELECT id FROM users WHERE id = :id LIMIT 1', ['id' => $userId]);
        return $row !== null ? (int) $row['id'] : null;
    }

    public function getApplicationPreferences(): array
    {
        $defaults = [
            'currency_code' => 'INR',
            'currency_symbol' => '₹',
            'date_format' => 'DD MMM YYYY',
            'default_page_size' => 15,
            'low_stock_alert_enabled' => true,
        ];

        $file = self::getConfigDirectory() . DIRECTORY_SEPARATOR . 'app_preferences.json';
        if (!is_file($file)) {
            return $defaults;
        }

        $raw = @file_get_contents($file);
        $decoded = $raw !== false ? json_decode($raw, true) : null;
        return is_array($decoded) ? array_merge($defaults, $decoded) : $defaults;
    }

    public function saveApplicationPreferences(array $prefs): array
    {
        $dir = self::getConfigDirectory();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create config directory.');
        }
        $merged = array_merge($this->getApplicationPreferences(), $prefs);
        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'app_preferences.json',
            json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
        return $merged;
    }
}
