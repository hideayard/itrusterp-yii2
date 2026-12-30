<?php

namespace app\components;

/**
 * Perhitungan PPN/PPh untuk penjualan & pembelian langsung.
 * Murni (tanpa DB) agar bisa diuji lewat tests/tax-entry-check.php.
 */
class TaxCalculator
{
    public static function amount(float $base, float $percent, bool $roundToWhole = false): float
    {
        if ($base <= 0 || $percent <= 0) {
            return 0.0;
        }
        $raw = $base * $percent / 100.0;

        return $roundToWhole ? round($raw, 0) : round($raw, 2);
    }

    /**
     * @return array{dpp:float,ppn:float,pph22:float,pph23:float,total:float,withheld:float,gross_due:float}
     */
    public static function forSale(float $dpp, float $ppnPercent, bool $ppnRound, float $pph22Percent, float $pph23Percent): array
    {
        $dpp = round(max(0.0, $dpp), 4);
        $ppn = self::amount($dpp, $ppnPercent, $ppnRound);
        $pph22 = self::amount($dpp, $pph22Percent);
        $pph23 = self::amount($dpp, $pph23Percent);
        $total = round($dpp + $ppn, 4);
        $withheld = round($pph22 + $pph23, 4);

        return [
            'dpp' => $dpp,
            'ppn' => $ppn,
            'pph22' => $pph22,
            'pph23' => $pph23,
            'total' => $total,
            'withheld' => $withheld,
            'gross_due' => round(max(0.0, $total - $withheld), 4),
        ];
    }

    /**
     * @return array{dpp:float,ppn:float,pph23:float,total:float,net_due:float}
     */
    public static function forPurchase(float $dpp, float $ppnPercent, float $pph23Percent): array
    {
        $dpp = round(max(0.0, $dpp), 4);
        $ppn = self::amount($dpp, $ppnPercent);
        $pph23 = self::amount($dpp, $pph23Percent);
        $total = round($dpp + $ppn, 4);

        return [
            'dpp' => $dpp,
            'ppn' => $ppn,
            'pph23' => $pph23,
            'total' => $total,
            'net_due' => round(max(0.0, $total - $pph23), 4),
        ];
    }
}
