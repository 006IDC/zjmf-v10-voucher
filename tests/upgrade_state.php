<?php
// Run the actual upgrade with a synthetic registry. Unexpected writes fail the test.
namespace app\common\lib { class Plugin {} }
namespace think\facade {
    final class Db
    {
        public static $registry;
        public static $official = false;
        public static $created = [];
        private $table;
        private $filters = [];
        public static function name($table)
        {
            $query = new self();
            $query->table = $table;
            return $query;
        }
        public function where($key, $value) { $this->filters[$key] = $value; return $this; }
        public static function execute($sql, $params = [])
        {
            if (!preg_match('/^(?:CREATE TABLE IF NOT EXISTS)\b/i', ltrim($sql))
                || strpos($sql, 'addon_six_voucher') === false) {
                throw new \RuntimeException('Unexpected upgrade SQL');
            }
            self::$created[] = $sql;
        }
        public function find() {
            if ($this->table !== 'plugin' || $this->filters['name'] !== 'IdcsmartVoucher') {
                throw new \RuntimeException('Do not inspect third-party hook names or versions');
            }
            return self::$official ? ['id'=>5] : null;
        }
    }
}
namespace {
    use think\facade\Db;
    function config($key) { return 'test_'; }
    function configuration($key) { return '10.7.5'; }
    require __DIR__ . '/../six_voucher/service/Schema.php';
    require __DIR__ . '/../six_voucher/SixVoucher.php';

    $plugin = new \addon\six_voucher\SixVoucher();
    foreach ([0, 1] as $enabled) {
        $custom = ['custom' => 'site-specific'];
        $expected = ['id' => 7, 'name' => 'SixVoucher', 'version' => '3.0.1',
            'status' => $enabled, 'config' => json_encode($custom)];
        Db::$registry = $expected;
        Db::$official = !$enabled;
        if (Db::$official) {
            try {
                $plugin->install();
                throw new RuntimeException('Fresh install allowed a conflicting provider');
            } catch (InvalidArgumentException $e) {
                if (Db::$created) throw new RuntimeException('Install wrote tables before conflict check');
            }
        }
        for ($pass = 0; $pass < 2; $pass++) {
            if ($plugin->upgrade() !== true || Db::$registry !== $expected) {
                throw new RuntimeException('Upgrade changed status or custom settings');
            }
        }
    }
    Db::$official = true;
    if ($plugin->upgrade() !== true || Db::$registry !== $expected) {
        throw new RuntimeException('A schema update must not change the selected provider');
    }
    try {
        \addon\six_voucher\service\Schema::assertCompatible();
        throw new RuntimeException('An upgrade incorrectly cleared the provider conflict');
    } catch (InvalidArgumentException $e) {
        echo "PASS schema upgrade preserves status and leaves duplicate providers blocked for use\n";
    }
    $reviewSql = array_filter(Db::$created, static function ($sql) {
        return strpos($sql, 'addon_six_voucher_basic_review') !== false;
    });
    if (count($reviewSql) !== 5) {
        throw new RuntimeException('Upgrade did not create the review table for each state');
    }
    echo "PASS replacement provider blocks install without blocking disabled upgrades\n";
    echo "PASS enabled and disabled upgrades preserve configuration\n";
}
