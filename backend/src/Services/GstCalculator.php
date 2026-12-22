<?php

declare(strict_types=1);

namespace App\Services;

final class GstCalculator
{
    /**
     * Calculate line-level and document-level GST totals using integer-paise arithmetic.
     *
     * @param list<array{
     *   quantity: string|float|int,
     *   unit_price: string|float|int,
     *   discount_percent?: string|float|int,
     *   gst_rate: string|float|int,
     *   tax_type?: string,
     *   is_tax_inclusive?: bool
     * }> $items
     * @return array{
     *   items: list<array<string, mixed>>,
     *   subtotal: string,
     *   discount_amount: string,
     *   taxable_amount: string,
     *   cgst_amount: string,
     *   sgst_amount: string,
     *   igst_amount: string,
     *   round_off: string,
     *   total_amount: string
     * }
     */
    public static function calculate(
        array $items,
        string $supplyType = 'intra_state',
        bool $autoRoundOff = false,
        string $discountType = 'none',
        string|float|int $discountValue = 0
    ): array {
        $subtotalPaise = 0;
        $discountPaiseTotal = 0;
        $taxablePaiseTotal = 0;
        $cgstPaiseTotal = 0;
        $sgstPaiseTotal = 0;
        $igstPaiseTotal = 0;
        $lineTotalPaiseSum = 0;

        $calculatedItems = [];

        foreach ($items as $item) {
            $qty = (float) $item['quantity'];
            $unitPricePaise = self::toPaise($item['unit_price']);
            $discountPct = (float) ($item['discount_percent'] ?? 0);
            $taxType = $item['tax_type'] ?? 'taxable';
            $gstRate = $taxType === 'taxable' ? (float) ($item['gst_rate'] ?? 0) : 0.0;
            $isInclusive = (bool) ($item['is_tax_inclusive'] ?? false);

            $grossPaise = (int) round($qty * $unitPricePaise, 0, PHP_ROUND_HALF_UP);
            $discountPaise = $discountPct > 0
                ? (int) round($grossPaise * ($discountPct / 100), 0, PHP_ROUND_HALF_UP)
                : 0;
            $netPaise = max(0, $grossPaise - $discountPaise);

            if ($isInclusive && $gstRate > 0) {
                $taxablePaise = (int) round($netPaise / (1 + ($gstRate / 100)), 0, PHP_ROUND_HALF_UP);
                $totalTaxPaise = $netPaise - $taxablePaise;
                $lineTotalPaise = $netPaise;
            } else {
                $taxablePaise = $netPaise;
                $totalTaxPaise = $gstRate > 0
                    ? (int) round($taxablePaise * ($gstRate / 100), 0, PHP_ROUND_HALF_UP)
                    : 0;
                $lineTotalPaise = $taxablePaise + $totalTaxPaise;
            }

            if ($supplyType === 'inter_state') {
                $cgstRate = 0.0;
                $sgstRate = 0.0;
                $igstRate = $gstRate;
                $cgstPaise = 0;
                $sgstPaise = 0;
                $igstPaise = $totalTaxPaise;
            } else {
                $cgstRate = round($gstRate / 2, 2);
                $sgstRate = round($gstRate / 2, 2);
                $igstRate = 0.0;
                $cgstPaise = (int) round($totalTaxPaise / 2, 0, PHP_ROUND_HALF_UP);
                $sgstPaise = $totalTaxPaise - $cgstPaise;
                $igstPaise = 0;
            }

            $subtotalPaise += $grossPaise;
            $discountPaiseTotal += $discountPaise;
            $taxablePaiseTotal += $taxablePaise;
            $cgstPaiseTotal += $cgstPaise;
            $sgstPaiseTotal += $sgstPaise;
            $igstPaiseTotal += $igstPaise;
            $lineTotalPaiseSum += $lineTotalPaise;

            $calculatedItems[] = [
                'quantity' => (string) (int) round($qty),
                'unit_price' => self::fromPaise($unitPricePaise),
                'discount_percent' => number_format($discountPct, 2, '.', ''),
                'discount_amount' => self::fromPaise($discountPaise),
                'taxable_amount' => self::fromPaise($taxablePaise),
                'gst_rate' => number_format($gstRate, 2, '.', ''),
                'cgst_rate' => number_format($cgstRate, 2, '.', ''),
                'sgst_rate' => number_format($sgstRate, 2, '.', ''),
                'igst_rate' => number_format($igstRate, 2, '.', ''),
                'cgst_amount' => self::fromPaise($cgstPaise),
                'sgst_amount' => self::fromPaise($sgstPaise),
                'igst_amount' => self::fromPaise($igstPaise),
                'line_total' => self::fromPaise($lineTotalPaise),
            ];
        }

        $invoiceDiscountPaise = 0;
        $discVal = (float) $discountValue;
        if ($discountType === 'percent' && $discVal > 0) {
            $pct = min(100.0, $discVal);
            $invoiceDiscountPaise = (int) round($lineTotalPaiseSum * ($pct / 100), 0, PHP_ROUND_HALF_UP);
        } elseif ($discountType === 'flat' && $discVal > 0) {
            $invoiceDiscountPaise = min($lineTotalPaiseSum, self::toPaise($discVal));
        }

        $afterInvoiceDiscountPaise = max(0, $lineTotalPaiseSum - $invoiceDiscountPaise);

        $roundOffPaise = 0;
        if ($autoRoundOff) {
            $roundedRupeesPaise = (int) round($afterInvoiceDiscountPaise / 100, 0, PHP_ROUND_HALF_UP) * 100;
            $roundOffPaise = $roundedRupeesPaise - $afterInvoiceDiscountPaise;
        }
        $grandTotalPaise = $afterInvoiceDiscountPaise + $roundOffPaise;

        return [
            'items' => $calculatedItems,
            'subtotal' => self::fromPaise($subtotalPaise),
            'discount_amount' => self::fromPaise($discountPaiseTotal + $invoiceDiscountPaise),
            'invoice_discount_amount' => self::fromPaise($invoiceDiscountPaise),
            'taxable_amount' => self::fromPaise($taxablePaiseTotal),
            'cgst_amount' => self::fromPaise($cgstPaiseTotal),
            'sgst_amount' => self::fromPaise($sgstPaiseTotal),
            'igst_amount' => self::fromPaise($igstPaiseTotal),
            'round_off' => self::fromPaise($roundOffPaise),
            'total_amount' => self::fromPaise($grandTotalPaise),
        ];
    }

    private static function toPaise(string|float|int $value): int
    {
        return (int) round(((float) $value) * 100, 0, PHP_ROUND_HALF_UP);
    }

    private static function fromPaise(int $paise): string
    {
        $sign = $paise < 0 ? '-' : '';
        $abs = abs($paise);
        $rupees = intdiv($abs, 100);
        $rem = $abs % 100;
        return sprintf('%s%d.%02d', $sign, $rupees, $rem);
    }
}
