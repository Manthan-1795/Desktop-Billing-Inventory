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
        $row['company_name'] = trim((string) ($row['company_name'] ?? '')) !== '' ? (string) $row['company_name'] : 'SIMRAN COLLECTION';
        $row['country'] = trim((string) ($row['country'] ?? '')) !== '' ? (string) $row['country'] : 'India';
        $row['barcode_footer_text'] = array_key_exists('barcode_footer_text', $row) && $row['barcode_footer_text'] !== null
            ? (string) $row['barcode_footer_text']
            : 'SIMRAN COLLECTION';
        $row['authorized_signatory_label'] = array_key_exists('authorized_signatory_label', $row) && $row['authorized_signatory_label'] !== null
            ? (string) $row['authorized_signatory_label']
            : 'Authorized Signatory';
        foreach ([
            'show_barcode_footer',
            'show_invoice_logo',
            'show_business_address',
            'show_contact_details',
            'show_gstin',
            'show_tagline',
        ] as $flag) {
            $row[$flag] = array_key_exists($flag, $row) ? (bool) (int) $row[$flag] : true;
        }
        return $row;
    }

    public function getBusinessProfile(): array
    {
        $company = $this->getCompanySettings();
        $invoice = $this->getInvoiceSettings();
        return array_merge($company, [
            'footer_note' => $invoice['footer_note'] ?? null,
            'terms_and_conditions' => $invoice['terms_and_conditions'] ?? null,
            'default_payment_terms' => $invoice['default_payment_terms'] ?? null,
            'bank_name' => $invoice['bank_name'] ?? null,
            'bank_account_number' => $invoice['bank_account_number'] ?? null,
            'bank_ifsc' => $invoice['bank_ifsc'] ?? null,
            'upi_id' => $invoice['upi_id'] ?? null,
        ]);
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
        $params = [
            'company_name' => $data['company_name'],
            'tagline' => $data['tagline'] ?? null,
            'invoice_header_name' => $data['invoice_header_name'] ?? null,
            'barcode_footer_text' => $data['barcode_footer_text'] ?? null,
            'authorized_signatory_label' => $data['authorized_signatory_label'] ?? 'Authorized Signatory',
            'show_barcode_footer' => !empty($data['show_barcode_footer']) ? 1 : 0,
            'show_invoice_logo' => !empty($data['show_invoice_logo']) ? 1 : 0,
            'show_business_address' => !empty($data['show_business_address']) ? 1 : 0,
            'show_contact_details' => !empty($data['show_contact_details']) ? 1 : 0,
            'show_gstin' => !empty($data['show_gstin']) ? 1 : 0,
            'show_tagline' => !empty($data['show_tagline']) ? 1 : 0,
            'legal_name' => $data['legal_name'] ?? null,
            'gstin' => $data['gstin'] ?? null,
            'pan' => $data['pan'] ?? null,
            'state_name' => $data['state_name'] ?? null,
            'state_code' => $data['state_code'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'website' => $data['website'] ?? null,
            'address_line1' => $data['address_line1'] ?? null,
            'address_line2' => $data['address_line2'] ?? null,
            'city' => $data['city'] ?? null,
            'pincode' => $data['pincode'] ?? null,
            'country' => !empty($data['country']) ? $data['country'] : 'India',
            'updated_by' => $userId,
        ];
        if ($existing === null) {
            $this->execute(
                'INSERT INTO company_settings (
                    company_name, tagline, invoice_header_name, barcode_footer_text, authorized_signatory_label,
                    show_barcode_footer, show_invoice_logo, show_business_address, show_contact_details, show_gstin, show_tagline,
                    legal_name, gstin, pan, state_name, state_code, phone, email, website,
                    address_line1, address_line2, city, pincode, country, updated_by
                 ) VALUES (
                    :company_name, :tagline, :invoice_header_name, :barcode_footer_text, :authorized_signatory_label,
                    :show_barcode_footer, :show_invoice_logo, :show_business_address, :show_contact_details, :show_gstin, :show_tagline,
                    :legal_name, :gstin, :pan, :state_name, :state_code, :phone, :email, :website,
                    :address_line1, :address_line2, :city, :pincode, :country, :updated_by
                 )',
                $params
            );
        } else {
            $this->execute(
                'UPDATE company_settings SET
                    company_name = :company_name,
                    tagline = :tagline,
                    invoice_header_name = :invoice_header_name,
                    barcode_footer_text = :barcode_footer_text,
                    authorized_signatory_label = :authorized_signatory_label,
                    show_barcode_footer = :show_barcode_footer,
                    show_invoice_logo = :show_invoice_logo,
                    show_business_address = :show_business_address,
                    show_contact_details = :show_contact_details,
                    show_gstin = :show_gstin,
                    show_tagline = :show_tagline,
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
                    country = :country,
                    updated_by = :updated_by
                 WHERE id = :id',
                array_merge($params, ['id' => (int) $existing['id']])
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
            'whatsapp_enabled' => true,
            'whatsapp_auto_popup' => false,
            'whatsapp_country_code' => '91',
            'whatsapp_template' => "Hello {customer},\n\nThank you for shopping at {business}.\nInvoice {invoice} · {date}\nTotal {total}\nPaid {paid}\nBalance due {balance}\n\nPlease find your invoice attached.",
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
