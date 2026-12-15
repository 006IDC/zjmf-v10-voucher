<?php
/** Read-only preflight for an existing native V10 database. Prints IDs, never customer content. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || count($argv) !== 2) {
    fwrite(STDERR, "Usage: php tools/inspect-history.php /absolute/path/to/v10\n");
    exit(2);
}
$root = realpath($argv[1]);
if (!$root || !is_file($root.'/vendor/autoload.php') || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')) {
    fwrite(STDERR, "V10 root with vendor and native database config required\n");
    exit(2);
}
require $root.'/config.php';
require $root.'/vendor/autoload.php';
try {
    $native = require $root.'/config/database.php';
    $connection = $native['connections']['mysql'];
    $prefix = (string)$connection['prefix'];
    if (!preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) throw new RuntimeException('Invalid table prefix');
    $dsn = 'mysql:host='.$connection['hostname'].';port='.$connection['hostport'].';dbname='.$connection['database'].';charset='.$connection['charset'];
    $pdo = new PDO($dsn,$connection['username'],$connection['password'],[PDO::ATTR_TIMEOUT=>5]);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $tables = [];
    $stmt = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
    $allTables=$stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($allTables as $name) {
        if (strpos($name, $prefix.'addon_six_voucher') === 0) $tables[] = $name;
    }
    sort($tables);
    $known = ['program'=>'addon_six_voucher_basic_program','grant'=>'addon_six_voucher_basic_grant','use'=>'addon_six_voucher_basic_use'];
    $oldProviderTables=[];
    foreach ($allTables as $name) {
        if (strpos($name,$prefix.'addon_idcsmart_voucher')===0
            || (strpos($name,$prefix.'addon_six_recommend')===0 && preg_match('/voucher|coupon/i',$name))) {
            $oldProviderTables[]=$name;
        }
    }
    sort($oldProviderTables);
    $out = ['table_names'=>$tables, 'legacy_table_names'=>array_values(array_diff($tables,array_map(static function ($v) use ($prefix) { return $prefix.$v; },$known))),
        'other_voucher_provider_table_names'=>$oldProviderTables];
    foreach ($known as $key=>$suffix) {
        $table = $prefix.$suffix;
        if (!in_array($table,$tables,true)) { $out[$key]=['present'=>false]; continue; }
        $quoted = '`'.$table.'`';
        $out[$key]=['present'=>true,'count'=>(int)$pdo->query('SELECT COUNT(*) FROM '.$quoted)->fetchColumn()];
    }
    if ($out['use']['present']) {
        $query = 'SELECT id,status FROM `'.$prefix.$known['use'].'` ORDER BY id';
        $out['use_by_status']=[];
        foreach ($pdo->query($query,PDO::FETCH_ASSOC) as $row) {
            $status=$row['status'];
            if (!isset($out['use_by_status'][$status])) $out['use_by_status'][$status]=['count'=>0,'ids'=>[]];
            ++$out['use_by_status'][$status]['count'];
            if (count($out['use_by_status'][$status]['ids'])<100) $out['use_by_status'][$status]['ids'][]=(int)$row['id'];
        }
        $query = 'SELECT u.id FROM `'.$prefix.$known['use'].'` u LEFT JOIN `'.$prefix.$known['grant'].'` g ON g.id=u.grant_id LEFT JOIN `'.$prefix.$known['program'].'` p ON p.id=g.program_id WHERE g.id IS NULL OR p.id IS NULL ORDER BY u.id';
        if ($out['grant']['present'] && $out['program']['present']) {
            $out['orphan_use_count']=(int)$pdo->query('SELECT COUNT(*) FROM ('.$query.') candidates')->fetchColumn();
            $out['orphan_use_ids']=$pdo->query($query.' LIMIT 100')->fetchAll(PDO::FETCH_COLUMN);
        }
        $query = "SELECT u.id FROM `{$prefix}{$known['use']}` u LEFT JOIN `{$prefix}order` o ON o.id=u.order_id WHERE u.status='reserved' AND (o.id IS NULL OR o.status NOT IN ('Unpaid','Paid')) ORDER BY u.id";
        $out['reserved_order_check_count']=(int)$pdo->query('SELECT COUNT(*) FROM ('.$query.') candidates')->fetchColumn();
        $out['reserved_order_check_ids']=$pdo->query($query.' LIMIT 100')->fetchAll(PDO::FETCH_COLUMN);
    }
    $stmt=$pdo->query("SELECT id,name,version,status FROM `{$prefix}plugin` WHERE module='addon' AND name IN ('SixVoucher','SixRecommend','IdcsmartVoucher') ORDER BY name,id");
    $out['plugin_identities']=$stmt->fetchAll(PDO::FETCH_ASSOC);
    $pdo->rollBack();
    echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),"\n";
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR,"Read-only inspection failed: ".get_class($e)."\n");
    exit(1);
}
