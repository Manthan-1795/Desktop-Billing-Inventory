<?php

declare(strict_types=1);

namespace App\Services;

/** A sale uses the entered selling price. Product and purchase tax settings never affect it. */
final class SalePricing
{
    // Existing invoice and return tables also store historical taxed transactions.
    private const ZERO_TAX = ['cgst_amount' => '0.00', 'sgst_amount' => '0.00', 'igst_amount' => '0.00'];

    private static function paise(string|int|float $value): int
    {
        return (int) round((float) $value * 100);
    }

    private static function amount(int $paise): string
    {
        return sprintf('%s%d.%02d', $paise < 0 ? '-' : '', intdiv(abs($paise), 100), abs($paise) % 100);
    }

    private static function percentage(int $amount, int $basisPoints): int
    {
        // Split before multiplying so even large quantities stay in integer arithmetic.
        return intdiv($amount, 10000) * $basisPoints
            + intdiv(($amount % 10000) * $basisPoints + 5000, 10000);
    }

    public static function calculate(
        array $items,
        bool $autoRoundOff = false,
        string $discountType = 'none',
        string $discountValue = '0.00'
    ): array {
        $subtotal = $itemDiscount = 0;
        $lines = [];
        foreach ($items as $item) {
            $quantity = (int) $item['quantity'];
            $price = self::paise($item['unit_price']);
            $rate = self::paise($item['discount_percent'] ?? 0);
            $gross = $quantity * $price;
            $discount = self::percentage($gross, $rate);
            $subtotal += $gross;
            $itemDiscount += $discount;
            $lineTotal = self::amount($gross - $discount);
            $lines[] = array_replace($item, self::ZERO_TAX, [
                'quantity' => (string) $quantity,
                'unit_price' => self::amount($price),
                'discount_percent' => self::amount($rate),
                'discount_amount' => self::amount($discount),
                'line_total' => $lineTotal,
                'taxable_amount' => $lineTotal,
                'tax_type' => 'non_gst',
                'is_tax_inclusive' => false,
                'gst_rate' => '0.00',
                'cgst_rate' => '0.00',
                'sgst_rate' => '0.00',
                'igst_rate' => '0.00',
            ]);
        }

        $net = $subtotal - $itemDiscount;
        $value = self::paise($discountValue);
        $invoiceDiscount = match ($discountType) {
            'percent' => self::percentage($net, min(10000, $value)),
            'flat' => min($net, $value),
            default => 0,
        };
        $due = $net - $invoiceDiscount;
        $total = $autoRoundOff ? intdiv($due + 50, 100) * 100 : $due;

        return self::ZERO_TAX + [
            'items' => $lines,
            'subtotal' => self::amount($subtotal),
            'discount_amount' => self::amount($itemDiscount + $invoiceDiscount),
            'taxable_amount' => self::amount($due),
            'round_off' => self::amount($total - $due),
            'total_amount' => self::amount($total),
        ];
    }

    /** Preview older drafts without changing stored prices, product snapshots or issued bills. */
    public static function draft(array $invoice, array $items): array
    {
        $price = self::calculate(
            $items,
            (float) $invoice['round_off'] !== 0.0,
            $invoice['discount_type'],
            $invoice['discount_value']
        );
        return array_replace($invoice, $price, [
            'is_tax_inclusive' => false,
            'balance_amount' => $price['total_amount'],
            'gst_amount' => '0.00',
        ]);
    }
}
