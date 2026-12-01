<?php

namespace app\components;

use Yii;
use yii\db\Query;

/**
 * Layanan kurs mata uang. Base/reporting currency = IDR.
 *
 * Konvensi rate: `rate` = berapa IDR untuk 1 unit mata uang tersebut.
 * - IDR       → rate 1
 * - USD 16000 → 1 USD = 16.000 IDR
 *
 * Rate diambil dari `currency_rates` (kolom `name` = tanggal, `rate` = nilai),
 * memakai baris terbaru (tanggal paling baru). Bila belum ada, fallback 1.
 */
class CurrencyRateService
{
    /** @return int ID mata uang IDR. */
    public function baseCurrencyId(): int
    {
        $id = (new Query())
            ->from('currencies')
            ->where(['name' => 'IDR'])
            ->select('id')
            ->scalar();

        if ($id !== false && $id !== null) {
            return (int) $id;
        }

        $id = (new Query())
            ->from('currencies')
            ->where(['active' => 1])
            ->orderBy(['id' => SORT_ASC])
            ->select('id')
            ->scalar();

        return (int) $id;
    }

    /**
     * Rate terbaru sebuah mata uang terhadap IDR.
     * IDR selalu 1. Currency tanpa rate fallback ke 1.
     */
    public function rate(int $currencyId): float
    {
        if ($currencyId === $this->baseCurrencyId()) {
            return 1.0;
        }

        $rate = (new Query())
            ->from('currency_rates')
            ->where(['currency_id' => $currencyId])
            ->orderBy(['name' => SORT_DESC, 'id' => SORT_DESC])
            ->select('rate')
            ->scalar();

        $value = $rate === false || $rate === null ? null : (float) $rate;

        return ($value !== null && $value > 0) ? $value : 1.0;
    }

    /** Konversi nominal mata uang asli menjadi IDR. */
    public function toIdr(float $amount, int $currencyId): float
    {
        return round($amount * $this->rate($currencyId), 2);
    }
}
