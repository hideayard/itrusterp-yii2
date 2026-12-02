<?php
/**
 * Bandingkan deployment BE lokal dengan server.
 *
 * Membandingkan:
 *   1. Health & koneksi database
 *   2. Versi PHP & environment
 *   3. Struktur database (hash per tabel, lalu rincian kolom yang berbeda)
 *   4. Daftar resource API (endpoint yang tersedia)
 *
 * Pemakaian:
 *   php scripts/compare-deployment.php
 *   php scripts/compare-deployment.php --remote=https://api.domain.com/admin/api/v1
 *   php scripts/compare-deployment.php --user=admin --pass=rahasia
 *   php scripts/compare-deployment.php --detail     # tampilkan rincian kolom perbedaan
 *
 * Kredensial juga bisa lewat env:
 *   CMP_LOCAL, CMP_REMOTE, CMP_USER, CMP_PASS
 *
 * Catatan: hanya membaca. Tidak ada data yang diubah.
 */

$opts = parseArgs($argv);

$local = $opts['local'] ?? getenv('CMP_LOCAL') ?: 'http://localhost:8888/admin/api/v1';
$remote = $opts['remote'] ?? getenv('CMP_REMOTE') ?: 'https://api.rimondaglobaldigital.com/admin/api/v1';
$user = $opts['user'] ?? getenv('CMP_USER') ?: 'admin';
$pass = $opts['pass'] ?? getenv('CMP_PASS') ?: 'admin123';
$detail = isset($opts['detail']);

echo "Membandingkan:\n";
echo "  LOKAL  : $local\n";
echo "  SERVER : $remote\n\n";

$localInfo = inspect($local, $user, $pass);
$remoteInfo = inspect($remote, $user, $pass);

$problems = 0;

// ---------------------------------------------------------------- kesehatan
echo "== Health ==\n";
foreach (['local' => $localInfo, 'remote' => $remoteInfo] as $name => $info) {
    $h = $info['health'];
    $status = $h['status'] ?? 'error';
    $db = $h['database'] ?? '?';
    $bad = $status !== 'ok' || $db !== 'connected';
    if ($bad) {
        $problems++;
    }
    printf("  %-7s status=%-9s database=%-10s %s\n", $name, $status, $db, $bad ? '<-- MASALAH' : '');
}

// ---------------------------------------------------------------- runtime
echo "\n== Runtime ==\n";
$ls = $localInfo['schema']['data'] ?? [];
$rs = $remoteInfo['schema']['data'] ?? [];

foreach (['app', 'env', 'php', 'database', 'table_count'] as $key) {
    $l = $ls[$key] ?? '(n/a)';
    $r = $rs[$key] ?? '(n/a)';
    $same = (string) $l === (string) $r;
    printf("  %-12s lokal=%-28s server=%-28s %s\n", $key, $l, $r, $same ? 'sama' : '<-- BEDA');
    if (!$same && in_array($key, ['php', 'table_count'], true)) {
        $problems++;
    }
}

// ---------------------------------------------------------------- struktur DB
echo "\n== Struktur database ==\n";
if ($ls === [] || $rs === []) {
    echo "  Tidak bisa dibandingkan (endpoint /system/schema tidak tersedia).\n";
    echo "  Pastikan kedua sisi memakai versi kode terbaru.\n";
    $problems++;
} else {
    $lTables = $ls['tables'] ?? [];
    $rTables = $rs['tables'] ?? [];

    $onlyLocal = array_diff_key($lTables, $rTables);
    $onlyRemote = array_diff_key($rTables, $lTables);
    $common = array_intersect_key($lTables, $rTables);

    $different = [];
    foreach ($common as $table => $hash) {
        if ($hash !== $rTables[$table]) {
            $different[$table] = true;
        }
    }

    printf(
        "  tabel: lokal=%d server=%d · sama=%d · berbeda=%d · hanya-lokal=%d · hanya-server=%d\n",
        count($lTables),
        count($rTables),
        count($common) - count($different),
        count($different),
        count($onlyLocal),
        count($onlyRemote)
    );

    if ($onlyLocal !== []) {
        echo "\n  Tabel hanya ada di LOKAL (belum di server):\n";
        foreach (array_keys($onlyLocal) as $t) {
            echo "    - $t\n";
        }
    }

    if ($onlyRemote !== []) {
        echo "\n  Tabel hanya ada di SERVER (belum di lokal):\n";
        foreach (array_keys($onlyRemote) as $t) {
            echo "    - $t\n";
        }
    }

    if ($different !== []) {
        echo "\n  Tabel dengan struktur BERBEDA:\n";
        foreach (array_keys($different) as $t) {
            $lHash = $lTables[$t] ?? '-';
            $rHash = $rTables[$t] ?? '-';
            echo "    - $t  (lokal:$lHash server:$rHash)\n";

            if ($detail) {
                showColumnDiff($local, $remote, $t, $user, $pass);
            }
        }
        if (!$detail) {
            echo "\n  (jalankan ulang dengan --detail untuk melihat kolom yang berbeda)\n";
        }
    }

    $problems += count($onlyLocal) + count($onlyRemote) + count($different);

    if ($different === [] && $onlyLocal === [] && $onlyRemote === []) {
        echo "  Semua tabel identik (kolom, tipe, nullability, default, index key).\n";
    }
}

// ---------------------------------------------------------------- resources
echo "\n== Resource API ==\n";
$lRes = array_column($localInfo['resources']['data'] ?? [], 'pattern');
$rRes = array_column($remoteInfo['resources']['data'] ?? [], 'pattern');
$missingRemote = array_diff($lRes, $rRes);
$extraRemote = array_diff($rRes, $lRes);

printf("  lokal=%d server=%d\n", count($lRes), count($rRes));
if ($missingRemote !== []) {
    echo "  Ada di lokal, TIDAK ada di server:\n";
    foreach ($missingRemote as $p) {
        echo "    - $p\n";
    }
    $problems += count($missingRemote);
}
if ($extraRemote !== []) {
    echo "  Ada di server, tidak di lokal:\n";
    foreach ($extraRemote as $p) {
        echo "    - $p\n";
    }
}
if ($missingRemote === [] && $extraRemote === []) {
    echo "  Daftar resource identik.\n";
}

// ---------------------------------------------------------------- ringkasan
echo "\n" . str_repeat('-', 60) . "\n";
if ($problems === 0) {
    echo "HASIL: server SELARAS dengan lokal (kode & struktur DB).\n";
    exit(0);
}

echo "HASIL: ditemukan $problems perbedaan/masalah. Lihat detail di atas.\n";
echo "Tip: periksa file migrasi di docker/mysql/*.sql dan pastikan\n";
echo "     container API sudah di-rebuild (docker compose up -d --build).\n";
exit(1);

/* ======================================================================== */

function parseArgs(array $argv): array
{
    $out = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (preg_match('/^--([a-zA-Z0-9_-]+)(?:=(.*))?$/', $arg, $m)) {
            $out[$m[1]] = $m[2] ?? true;
        }
    }

    return $out;
}

/** Ambil health, schema, dan resources dari satu deployment. */
function inspect(string $base, string $user, string $pass): array
{
    $health = json_decode((string) httpGet($base), true)['data'] ?? [];

    [$loginStatus, $loginBody] = httpPost($base . '/login', ['login' => $user, 'password' => $pass]);
    $token = json_decode($loginBody, true)['token'] ?? '';
    if ($token === '') {
        echo "  ! login gagal ke $base (HTTP $loginStatus): " . substr($loginBody, 0, 120) . "\n";
    }

    $auth = $token !== '' ? ['Authorization: Bearer ' . $token] : [];

    return [
        'health' => $health,
        'schema' => json_decode((string) httpGet($base . '/system/schema', $auth), true) ?? [],
        'resources' => json_decode((string) httpGet($base . '/system/resources', $auth), true) ?? [],
    ];
}

/** Tampilkan selisih kolom satu tabel antara lokal dan server. */
function showColumnDiff(string $local, string $remote, string $table, string $user, string $pass): void
{
    $l = columnsOf($local, $table, $user, $pass);
    $r = columnsOf($remote, $table, $user, $pass);
    if ($l === [] || $r === []) {
        echo "      (tidak bisa mengambil rincian kolom)\n";
        return;
    }

    foreach (array_diff_key($l, $r) as $name => $def) {
        echo "      + hanya di lokal : $name ({$def['type']})\n";
    }
    foreach (array_diff_key($r, $l) as $name => $def) {
        echo "      - hanya di server: $name ({$def['type']})\n";
    }
    foreach (array_intersect_key($l, $r) as $name => $def) {
        if ($def !== $r[$name]) {
            echo "      ~ beda definisi  : $name (lokal: {$def['type']}, server: {$r[$name]['type']})\n";
        }
    }
}

function columnsOf(string $base, string $table, string $user, string $pass): array
{
    static $tokens = [];

    if (!isset($tokens[$base])) {
        [, $body] = httpPost($base . '/login', ['login' => $user, 'password' => $pass]);
        $tokens[$base] = json_decode($body, true)['token'] ?? '';
    }

    $auth = $tokens[$base] !== '' ? ['Authorization: Bearer ' . $tokens[$base]] : [];
    $body = json_decode((string) httpGet($base . '/system/table-columns?table=' . urlencode($table), $auth), true);
    $rows = $body['data']['columns'] ?? [];

    $out = [];
    foreach ($rows as $c) {
        $out[$c['name']] = [
            'type' => $c['type'],
            'nullable' => $c['nullable'],
            'default' => $c['default'],
            'key' => $c['key'],
        ];
    }

    return $out;
}

function httpGet(string $url, array $headers = []): ?string
{
    return httpRequest($url, null, $headers)[1];
}

function httpPost(string $url, array $data, array $headers = []): array
{
    [$status, $body] = httpRequest($url, $data, $headers);

    return [$status, $body];
}

/** @return array{0:int,1:string} [status HTTP, body] */
function httpRequest(string $url, ?array $data, array $headers = []): array
{
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
    ];
    if ($data !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($data);
        $opts[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, $opts);
    $out = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($out === false) {
        echo '  ! request gagal: ' . curl_error($ch) . "\n";
    }
    curl_close($ch);

    return [$status, $out === false ? '' : (string) $out];
}
