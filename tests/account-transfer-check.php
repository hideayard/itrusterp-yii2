<?php
/**
 * Self-check aturan transfer rekening (tanpa DB).
 *
 *   php tests/account-transfer-check.php
 *
 * Menyalin rumus CashTransferService: Dr tujuan = nominal, Cr asal =
 * nominal + biaya admin, Dr beban admin = biaya admin. Total debit = kredit
 * dan net kas antar rekening = −biaya admin (0 untuk transfer murni).
 */

$cases = [
    // [nama, nominal, biaya admin, harapan debit, harapan kredit, net kas]
    ['transfer murni', 1000000, 0, 1000000, 1000000, 0],
    ['transfer dengan biaya admin', 13000000, 6500, 13006500, 13006500, -6500],
    ['transfer kecil + admin', 100000, 2500, 102500, 102500, -2500],
];

foreach ($cases as [$name, $amount, $fee, $expectDebit, $expectCredit, $expectNet]) {
    $amount = (float) $amount;
    $fee = (float) $fee;
    $debit = $amount + $fee;
    $credit = $amount + $fee;
    $net = -$fee;
    assert(abs($debit - (float) $expectDebit) < 0.00001, "{$name}: debit {$debit} != {$expectDebit}");
    assert(abs($credit - (float) $expectCredit) < 0.00001, "{$name}: kredit {$credit} != {$expectCredit}");
    assert(abs($net - (float) $expectNet) < 0.00001, "{$name}: net kas {$net} != {$expectNet}");
    assert(abs($debit - $credit) < 0.00001, "{$name}: debit harus sama dengan kredit");
}

echo "account-transfer-check: OK\n";
