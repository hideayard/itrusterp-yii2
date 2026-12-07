<?php
/**
 * Self-check aturan alokasi dana (tanpa DB).
 *
 *   php tests/fund-allocation-check.php
 *
 * Memeriksa perhitungan pembagian pemasukan (kas dulu sampai target, sisanya
 * accounting) dan pemakaian (accounting dulu, sisa jadi permintaan kas).
 * Fungsi pembagi di bawah sengaja menyalin rumus FundService::income/spend —
 * bila rumus berubah, ubah keduanya dan jalankan ulang skrip ini.
 */

function split_income(float $amount, float $kasBalance, float $target): array
{
    $deficit = max(0.0, round($target - $kasBalance, 4));
    $toKas = round(min($amount, $deficit), 4);

    return ['to_kas' => $toKas, 'to_accounting' => round($amount - $toKas, 4)];
}

function split_spend(float $amount, float $accountingBalance): array
{
    $fromAccounting = round(min($amount, max(0.0, $accountingBalance)), 4);

    return ['from_accounting' => $fromAccounting, 'requested_kas' => round($amount - $fromAccounting, 4)];
}

$cases = [
    // [nama, pemasukan, saldo kas, target, harapan to_kas, to_accounting]
    ['kas terisi penuh lebih dulu', 500000, 0, 1000000, 500000, 0],
    ['kas penuh lalu sisa accounting', 1500000, 0, 1000000, 1000000, 500000],
    ['kas sudah sebagian terisi', 800000, 400000, 1000000, 600000, 200000],
    ['kas sudah penuh', 300000, 1000000, 1000000, 0, 300000],
];

foreach ($cases as [$name, $amount, $kas, $target, $expectKas, $expectAcc]) {
    $got = split_income($amount, $kas, $target);
    assert($got['to_kas'] === (float) $expectKas, "{$name}: to_kas {$got['to_kas']} != {$expectKas}");
    assert($got['to_accounting'] === (float) $expectAcc, "{$name}: to_accounting {$got['to_accounting']} != {$expectAcc}");
}

$spendCases = [
    // [nama, pemakaian, saldo accounting, harapan from_accounting, requested_kas]
    ['accounting cukup', 200000, 500000, 200000, 0],
    ['accounting pas', 500000, 500000, 500000, 0],
    ['accounting kurang', 700000, 500000, 500000, 200000],
    ['accounting kosong', 300000, 0, 0, 300000],
];

foreach ($spendCases as [$name, $amount, $balance, $expectFrom, $expectReq]) {
    $got = split_spend($amount, $balance);
    assert($got['from_accounting'] === (float) $expectFrom, "{$name}: from_accounting {$got['from_accounting']} != {$expectFrom}");
    assert($got['requested_kas'] === (float) $expectReq, "{$name}: requested_kas {$got['requested_kas']} != {$expectReq}");
}

/**
 * Cermin FundService::settleExpense: accounting menanggung min(committed,
 * actual); sisa pengembalian bila realisasi lebih kecil; kebutuhan kas =
 * max(0, actual − committed).
 */
function settle(float $committed, float $actual, bool $hasRequest): array
{
    $returned = $actual < $committed ? round($committed - $actual, 4) : 0.0;
    $needKas = round(max(0.0, $actual - $committed), 4);

    return [
        'returned' => $returned,
        'need_kas' => $needKas,
        'request_active' => $hasRequest && $needKas > 0,
    ];
}

$settleCases = [
    // [nama, committed, actual, hasRequest, harapan returned, harapan need_kas]
    ['realisasi lebih kecil', 1000000, 800000, false, 200000, 0],
    ['realisasi sama', 1000000, 1000000, false, 0, 0],
    ['realisasi lebih besar tanpa kas', 500000, 700000, false, 0, 200000],
    ['realisasi lebih besar dengan kas', 500000, 700000, true, 0, 200000],
    ['realisasi jauh lebih kecil, request dibatalkan', 1000000, 500000, true, 500000, 0],
];

foreach ($settleCases as [$name, $committed, $actual, $hasReq, $expectReturned, $expectNeedKas]) {
    $got = settle($committed, $actual, $hasReq);
    assert($got['returned'] === (float) $expectReturned, "{$name}: returned {$got['returned']} != {$expectReturned}");
    assert($got['need_kas'] === (float) $expectNeedKas, "{$name}: need_kas {$got['need_kas']} != {$expectNeedKas}");
}

echo "OK — semua skenario alokasi & realisasi dana lolos.\n";
