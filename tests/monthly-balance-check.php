<?php
/**
 * Self-check perhitungan saldo berjalan bulanan (tanpa DB).
 *
 *   php tests/monthly-balance-check.php
 *
 * Meniru rumus AccountDashboardController::monthlyReport():
 *   net      = pemasukan − pengeluaran (jurnal + operasional)
 *   opening  = closing bulan sebelumnya
 *   closing  = opening + net
 *
 * Bila rumus di controller berubah, ubah juga di sini dan jalankan ulang.
 */

function monthly_rows(float $opening, array $months): array
{
    $rows = [];
    $running = $opening;
    foreach ($months as [$bucket, $income, $expense]) {
        $net = round($income - $expense, 2);
        $before = round($running, 2);
        $running += $net;
        $rows[] = [
            'bucket' => $bucket,
            'income' => round($income, 2),
            'expense' => round($expense, 2),
            'net' => $net,
            'opening_balance' => $before,
            'closing_balance' => round($running, 2),
        ];
    }

    return $rows;
}

$rows = monthly_rows(1000000, [
    ['2026-10', 5000000, 3000000], // closing 3.000.000
    ['2026-11', 4000000, 4500000], // closing 2.500.000 (rugi)
    ['2026-12', 7000000, 2000000], // closing 7.500.000
]);

assert(count($rows) === 3, 'harus ada 3 baris bulanan');

foreach ($rows as $i => $row) {
    assert(
        abs($row['net'] - ($row['income'] - $row['expense'])) < 0.001,
        "{$row['bucket']}: net tidak sama dengan pemasukan − pengeluaran",
    );
    assert(
        abs($row['closing_balance'] - ($row['opening_balance'] + $row['net'])) < 0.001,
        "{$row['bucket']}: closing != opening + net",
    );
    if ($i > 0) {
        assert(
            $row['opening_balance'] === $rows[$i - 1]['closing_balance'],
            "{$row['bucket']}: saldo awal harus tersambung dari saldo akhir bulan lalu",
        );
    }
}

assert($rows[0]['opening_balance'] === 1000000.0, 'saldo awal periode pertama salah');
assert($rows[2]['closing_balance'] === 7500000.0, 'saldo akhir terakhir harus 7.500.000');

echo "OK — saldo berjalan bulanan tersambung dan konsisten.\n";
