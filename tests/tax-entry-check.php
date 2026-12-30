<?php
/**
 * Self-check perhitungan PPN/PPh penjualan & pembelian (tanpa DB).
 *
 *   php tests/tax-entry-check.php
 *
 * Memakai TaxCalculator asli agar rumus service selalu teruji.
 */

require __DIR__ . '/../components/TaxCalculator.php';

use app\components\TaxCalculator;

$sale = TaxCalculator::forSale(1000000, 11, true, 1.5, 2);
assert($sale['ppn'] === 110000.0, 'PPN 11% dari 1.000.000 harus 110.000');
assert($sale['pph22'] === 15000.0, 'PPh 22 1,5% harus 15.000');
assert($sale['pph23'] === 20000.0, 'PPh 23 2% harus 20.000');
assert($sale['total'] === 1110000.0, 'Total = DPP + PPN');
assert($sale['withheld'] === 35000.0, 'Total PPh dipotong');
assert($sale['gross_due'] === 1075000.0, 'Yang dibayar pelanggan = total - PPh');
assert(abs(($sale['dpp'] + $sale['ppn']) - ($sale['gross_due'] + $sale['withheld'])) < 0.0001, 'Jurnal penjualan seimbang');

$rounded = TaxCalculator::forSale(100050, 11, true, 0, 0);
assert($rounded['ppn'] === 11006.0, 'PPN dibulatkan ke rupiah penuh');
$exact = TaxCalculator::forSale(100050, 11, false, 0, 0);
assert($exact['ppn'] === 11005.5, 'PPN tanpa pembulatan memakai 2 desimal');

$purchase = TaxCalculator::forPurchase(500000, 11, 2);
assert($purchase['ppn'] === 55000.0, 'PPN Masukan 11% harus 55.000');
assert($purchase['pph23'] === 10000.0, 'PPh 23 2% harus 10.000');
assert($purchase['total'] === 555000.0, 'Total pembelian = DPP + PPN');
assert($purchase['net_due'] === 545000.0, 'Kas ke vendor = total - PPh 23');
assert(abs(($purchase['dpp'] + $purchase['ppn']) - ($purchase['net_due'] + $purchase['pph23'])) < 0.0001, 'Jurnal pembelian seimbang');

echo "tax-entry-check: OK\n";
