<?php
/** Read-only HTTP/SQL comparison of voucher status filters on the isolated native 10.7.5 fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || count($argv) !== 2) { fwrite(STDERR, "Usage: php tests/native_status_http.php ISOLATED_ROOT\n"); exit(2); }
$root = realpath($argv[1]); $base = rtrim((string) getenv('V10_TEST_BASE'), '/');
if ($root !== '/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base !== 'http://127.0.0.1:18995' || !is_file($root.'/config.php')
    || !is_file($root.'/config/database.php') || !is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "Refusing non-isolated native host\n"); exit(2);
}
$admin = (string) getenv('V10_TEST_ADMIN_JWT'); $client = (string) getenv('V10_TEST_CLIENT_JWT');
$usedOrder = (string) getenv('V10_STATUS_USED_ORDER_ID');
if ($usedOrder !== '' && $usedOrder !== '28') { fwrite(STDERR, "Only isolated order 28 may be asserted as paid\n"); exit(2); }
if (substr_count($admin, '.') !== 2 || substr_count($client, '.') !== 2) {
    fwrite(STDERR, "Isolated JWTs required\n"); exit(2);
}
require $root.'/config.php'; require $root.'/vendor/autoload.php';
$native = require $root.'/config/database.php'; $db = $native['connections']['mysql'];
if (!preg_match('/^v10_public_[A-Za-z0-9_]+$/D', (string) $db['database'])
    || (string) $db['database'] === 'v10_public_lifecycle_single'
    || !in_array((string) $db['hostname'], ['127.0.0.1', 'localhost'], true)
    || (string) $db['hostport'] !== '18996' || (string) getenv('V10_TEST_DB_PORT') !== '18996'
    || !preg_match('/^[A-Za-z0-9_]*$/D', (string) $db['prefix'])) {
    fwrite(STDERR, "Refusing non-isolated database\n"); exit(2);
}
try {
    $prefix = (string) $db['prefix'];
    $pdo = new PDO('mysql:host='.$db['hostname'].';port='.$db['hostport'].';dbname='.$db['database'].';charset='.$db['charset'],
        $db['username'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    $pdo->exec('SET TRANSACTION READ ONLY'); $pdo->beginTransaction();
    $now = time();
    $programs = $pdo->query('SELECT id,title,start_at,end_at FROM `'.$prefix.'addon_six_voucher_basic_program` ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $grants = $pdo->query('SELECT g.id,g.active_order_id,p.start_at,p.end_at,u.status use_status FROM `'.$prefix.'addon_six_voucher_basic_grant` g JOIN `'.$prefix.'addon_six_voucher_basic_program` p ON p.id=g.program_id LEFT JOIN `'.$prefix.'addon_six_voucher_basic_use` u ON u.grant_id=g.id AND u.order_id=g.active_order_id WHERE g.client_id=1 ORDER BY g.id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $sampleUses = $pdo->query('SELECT order_id,grant_id,status FROM `'.$prefix.'addon_six_voucher_basic_use` WHERE order_id IN (20,24,25,28) ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC);
    $sampleExpected = [20 => ['released', null], 24 => ['reserved', 1], 25 => ['reserved', 108],
        28 => [$usedOrder === '28' ? 'used' : 'reserved', 107]];
    if (count($sampleUses) !== count($sampleExpected)) throw new RuntimeException('Isolated order samples missing');
    foreach ($sampleUses as $sample) {
        $orderId = (int) $sample['order_id'];
        if (!isset($sampleExpected[$orderId]) || (string) $sample['status'] !== $sampleExpected[$orderId][0]
            || ($sampleExpected[$orderId][1] !== null && (int) $sample['grant_id'] !== $sampleExpected[$orderId][1])) {
            throw new RuntimeException('Isolated released/reserved order sample changed');
        }
    }
    if ($usedOrder === '28') {
        $order28 = $pdo->query('SELECT status,client_id FROM `'.$prefix.'order` WHERE id=28')->fetch(PDO::FETCH_ASSOC);
        if (!$order28 || (string) $order28['status'] !== 'Paid' || (int) $order28['client_id'] !== 1) {
            throw new RuntimeException('Isolated paid order 28 fact missing');
        }
    }
    $programState = static function (array $row) use ($now): string {
        return (int) $row['end_at'] <= $now ? 'expired' : ((int) $row['start_at'] > $now ? 'upcoming' : 'active');
    };
    $grantState = static function (array $row) use ($now): string {
        if ($row['active_order_id'] !== null) return in_array($row['use_status'], ['reserved', 'used'], true) ? $row['use_status'] : 'unavailable';
        return (int) $row['end_at'] <= $now ? 'expired' : ((int) $row['start_at'] > $now ? 'upcoming' : 'available');
    };
    $get = static function (string $path, string $jwt, array $params) use ($base): array {
        $ch = curl_init($base.$path.'?'.http_build_query($params));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$jwt, 'Accept: application/json']]);
        $raw = curl_exec($ch); $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if ($http !== 200 || !is_array($json) || (int) ($json['status'] ?? 0) !== 200) {
            throw new RuntimeException('Read-only native list failed: HTTP '.$http.', API '.(int) ($json['status'] ?? 0));
        }
        return (array) ($json['data'] ?? []);
    };
    $checkPages = static function (string $path, string $jwt, array $expected, array $params, bool $clientList) use ($get): void {
        $all = []; $total = null;
        for ($page = 1; $page <= max(1, (int) ceil(count($expected)/30)); $page++) {
            $data = $get($path, $jwt, $params + ['page' => $page, 'limit' => 30]);
            $view = $clientList ? ($data['vouchers'] ?? []) : $data;
            if ($total === null) $total = (int) ($view['total'] ?? -1);
            if ((int) ($view['total'] ?? -1) !== $total || (int) ($view['page'] ?? 0) !== $page) {
                throw new RuntimeException('Native list page metadata differs');
            }
            foreach (($view['list'] ?? []) as $row) $all[] = [(int) ($row[$clientList ? 'grant_id' : 'id'] ?? 0), (string) ($row['state'] ?? '')];
        }
        if ($total !== count($expected) || $all !== $expected) throw new RuntimeException('Native status list IDs/states or filtered total differ');
    };
    $summary = ['client' => [], 'admin' => []];
    foreach (['available', 'upcoming', 'reserved', 'used', 'expired', 'all'] as $status) {
        $expected = [];
        foreach ($grants as $row) {
            $state = $grantState($row);
            if ($status === 'all' || $status === $state) $expected[] = [(int) $row['id'], $state];
        }
        $checkPages('/console/v1/six_voucher_basic/available', $client, $expected, ['status' => $status], true);
        $summary['client'][$status] = count($expected);
    }
    $default = $get('/console/v1/six_voucher_basic/available', $client, ['page' => 1, 'limit' => 30]);
    if ((int) ($default['vouchers']['total'] ?? -1) !== $summary['client']['available']) {
        throw new RuntimeException('Default client list must remain available-only');
    }
    foreach (['active', 'upcoming', 'expired', 'all'] as $status) {
        $expected = [];
        foreach ($programs as $row) {
            $state = $programState($row);
            if ($status === 'all' || $status === $state) $expected[] = [(int) $row['id'], $state];
        }
        $checkPages('/hgeihssx/v1/six_voucher_basic/programs', $admin, $expected, ['status' => $status], false);
        $summary['admin'][$status] = count($expected);
    }
    $keywordExpected = [];
    foreach ($programs as $row) if (stripos((string) $row['title'], 'native') !== false && $programState($row) === 'active') {
        $keywordExpected[] = [(int) $row['id'], 'active'];
    }
    $checkPages('/hgeihssx/v1/six_voucher_basic/programs', $admin, $keywordExpected,
        ['status' => 'active', 'keyword' => 'native'], false);
    if ($summary['client']['reserved'] < 1 || $summary['client']['available'] < 1) {
        throw new RuntimeException('Fixture lacks reserved and available normal controls');
    }
    $reservedIds = [];
    foreach ($grants as $grant) if ($grantState($grant) === 'reserved') $reservedIds[] = (int) $grant['id'];
    foreach ($usedOrder === '28' ? [1, 108] : [1, 108, 107] as $reservedId) if (!in_array($reservedId, $reservedIds, true)) {
        throw new RuntimeException('Isolated reserved grant missing from own-client history');
    }
    if ($usedOrder === '28') {
        $usedIds = [];
        foreach ($grants as $grant) if ($grantState($grant) === 'used') $usedIds[] = (int) $grant['id'];
        if (!in_array(107, $usedIds, true)) throw new RuntimeException('Paid grant 107 missing from own-client used history');
    }
    if ($summary['client']['all'] <= $summary['client']['available']) {
        throw new RuntimeException('Historical all-status list did not include non-available grants');
    }
    $pdo->commit();
    echo json_encode(['result' => 'pass', 'read_only' => true, 'sample_orders' => [20,24,25,28],
        'counts' => $summary, 'used_sample_present' => $summary['client']['used'] > 0], JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'Status filter check failed: '.$e->getMessage()."\n"); exit(1);
}
