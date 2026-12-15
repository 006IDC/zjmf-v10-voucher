<?php
namespace app\common\model {
    use think\facade\Db;

    final class OrderModel
    {
        public static $reportWrongAmount = false;

        public function updateAmount(array $operation): array
        {
            $id = $operation['id'];
            $item = Db::name('order_item')->where('id', $operation['order_item_id'])->find();
            Db::name('order_item')->insert([
                'order_id' => $id, 'type' => 'manual', 'amount' => $operation['amount'],
                'description' => $operation['description'], 'host_id' => $item['host_id'], 'product_id' => $item['product_id'],
            ]);
            $order = Db::name('order')->where('id', $id)->find();
            $adjusted = bcadd($order['amount'], $operation['amount'], 2);
            Db::name('order')->where('id', $id)->update([
                'amount' => self::$reportWrongAmount ? '0.00' : $adjusted, 'amount_unpaid' => $adjusted,
            ]);
            return ['status' => 200];
        }
    }
}
namespace {
    use addon\six_voucher\service\Amount;
    use addon\six_voucher\service\Checkout;
    use addon\six_voucher\service\Grants;
    use addon\six_voucher\service\Schema;
    use app\common\model\OrderModel;
    use think\facade\Db;

    require __DIR__.'/support/MemoryDb.php';
    foreach (['Amount', 'Checkout', 'Grants', 'Schema', 'OrderGate'] as $class) {
        require __DIR__.'/../six_voucher/service/'.$class.'.php';
    }

    $actor = 11;
    function get_client_id($effective = true) { return $GLOBALS['actor']; }
    function configuration($key) { return $key === 'system_version' ? '10.7.5' : null; }
    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
        echo 'PASS '.$message.PHP_EOL;
    }
    function rejects(callable $operation, string $exception, string $message): void
    {
        try {
            $operation();
        } catch (\Throwable $error) {
            if ($error instanceof $exception) {
                check(true, $message);
                return;
            }
            throw $error;
        }
        throw new \RuntimeException($message);
    }

    $adminAuth = require __DIR__.'/../six_voucher/auth.php';
    check(count($adminAuth) === 2 && !in_array('addon\\six_voucher\\controller\\AdminController::resolveOrphan',
        $adminAuth[0]['auth_rule'], true) && in_array('addon\\six_voucher\\controller\\AdminController::resolveOrphan',
        $adminAuth[1]['auth_rule'], true), 'manual resolution has a separate administrator permission');

    $sqliteDriver = class_exists('Pdo\Sqlite') ? 'Pdo\Sqlite' : 'PDO';
    Db::$pdo = new $sqliteDriver('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $register = method_exists(Db::$pdo, 'createFunction') ? 'createFunction' : 'sqliteCreateFunction';
    Db::$pdo->$register('DATABASE', static function () { return 'synthetic'; }, 0);
    Db::$pdo->$register('GET_LOCK', static function () { return 1; }, 2);
    Db::$pdo->$register('RELEASE_LOCK', static function () { return 1; }, 1);
    Db::$pdo->exec(<<<'SQL'
        CREATE TABLE 'order' (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, type TEXT,
            amount TEXT, amount_unpaid TEXT, credit TEXT, pay_time INTEGER, is_recycle INTEGER DEFAULT 0);
        CREATE TABLE order_item (id INTEGER PRIMARY KEY, order_id INTEGER, type TEXT, amount TEXT,
            description TEXT, host_id INTEGER, product_id INTEGER);
        CREATE TABLE order_tmp (id INTEGER PRIMARY KEY, order_id INTEGER);
        CREATE TABLE 'transaction' (id INTEGER PRIMARY KEY, order_id INTEGER);
        CREATE TABLE product (id INTEGER PRIMARY KEY,name TEXT);
        INSERT INTO product VALUES (21,'同名'),(22,'同名');
        CREATE TABLE client (id INTEGER PRIMARY KEY, status INTEGER);
        INSERT INTO client VALUES (11,1),(12,1),(13,0);
        CREATE TABLE plugin (name TEXT, module TEXT, status INTEGER, version TEXT);
        CREATE TABLE addon_six_voucher_basic_program (id INTEGER PRIMARY KEY, title TEXT, face_cents INTEGER,
            start_at INTEGER,end_at INTEGER,product_ids TEXT,created_at INTEGER);
        CREATE TABLE addon_six_voucher_basic_grant (id INTEGER PRIMARY KEY, program_id INTEGER,client_id INTEGER,
            active_order_id INTEGER UNIQUE,issued_at INTEGER,UNIQUE(program_id,client_id));
        CREATE TABLE addon_six_voucher_basic_use (id INTEGER PRIMARY KEY, grant_id INTEGER,order_id INTEGER UNIQUE,
            item_id INTEGER,order_cents INTEGER,discount_cents INTEGER,status TEXT,created_at INTEGER);
        CREATE TABLE addon_six_voucher_basic_review (id INTEGER PRIMARY KEY, use_id INTEGER UNIQUE,
            decision TEXT, note TEXT, admin_id INTEGER, decided_at INTEGER);
        SQL);
    // Works without other self-developed addons or their hook registry.
    Schema::assertCompatible();
    Db::name('plugin')->insert(['name' => 'IdcsmartVoucher', 'module' => 'addon', 'status' => 1, 'version' => '1.0']);
    rejects([Schema::class, 'assertCompatible'], \InvalidArgumentException::class, 'enabled official voucher remains a conflict');
    Db::name('plugin')->where('name', 'IdcsmartVoucher')->update(['status' => 0]);
    Schema::assertCompatible();
    $createOrder = static function (int $id, int $clientId = 11) {
        Db::$pdo->prepare("INSERT INTO 'order' (id,client_id,status,type,amount,amount_unpaid,credit,pay_time)
            VALUES (?,?,'Unpaid','new','100.00','100.00','0.00',0)")->execute([$id, $clientId]);
        Db::$pdo->prepare("INSERT INTO order_item (order_id,type,amount,host_id,product_id) VALUES
            (?,'host','80.00',?,22),(?,'host','20.00',?,21)")->execute([$id, $id * 2, $id, $id * 2 + 1]);
    };
    function hook($name, $params) {
        return $name === 'plugin_check_client_limit' && $params['client_id'] === 12 ? [['status'=>400]] : [];
    }
    $window = ['start_at' => time() - 20, 'end_at' => time() + 3600, 'product_ids' => [21]];
    $program = Grants::create(['title' => 'Example', 'amount' => '30.25'] + $window);
    check(Grants::programs()['list'][0]['product_labels']===['同名 #21'], 'show scoped product name and id');
    rejects(static function () use ($program) { Grants::issue($program, 12); }, \InvalidArgumentException::class, 'client scope also applies to manually entered ids');
    $grant = Grants::issue($program, 11);
    check(Grants::issue($program, 11) === $grant, 'repeated issue preserves one grant per customer');
    rejects(static function () use ($program) { Grants::issue($program, 13); }, \InvalidArgumentException::class, 'disabled customer cannot receive a grant');
    rejects(static function () use ($grant) { Grants::eligibleProgram($grant, 12); }, \InvalidArgumentException::class, 'another customer cannot use the grant');
    rejects(static function () { Amount::cents('0.001'); }, \InvalidArgumentException::class, 'fractional cents are rejected');
    $future = Grants::create(['title' => 'Future', 'amount' => '0.50', 'start_at' => time()+120] + $window);
    $futureGrant = Grants::issue($future, 11);
    rejects(static function () use ($futureGrant) { Grants::eligibleProgram($futureGrant, 11); }, \InvalidArgumentException::class, 'future grant cannot be used early');

    $useVoucher = static function (int $orderId, int $grantId) {
        Db::transaction(static function () use ($orderId, $grantId) {
            Checkout::attach(['id' => $orderId, 'customfield' => [Checkout::FIELD => $grantId]]);
        });
    };
    $readOrder = static function (int $id) {
        return Db::$pdo->query('SELECT * FROM "order" WHERE id='.(int) $id)->fetch(\PDO::FETCH_ASSOC);
    };
    $status = static function (int $id) {
        return Db::name(Schema::USE)->where('order_id', $id)->value('status');
    };

    $createOrder(1);
    $createOrder(2);
    $createOrder(3, 12);
    // Upgrading tables does not choose a provider. An active official voucher must
    // prevent a new discount even when a site has left both plugins enabled.
    Db::name('plugin')->insert(['name' => 'SixVoucher', 'module' => 'addon', 'status' => 1, 'version' => '1.0.0']);
    Db::name('plugin')->where('name', 'IdcsmartVoucher')->update(['status' => 1]);
    rejects(static function () use ($useVoucher, $grant) { $useVoucher(1, $grant); }, \InvalidArgumentException::class, 'two providers cannot discount the order');
    check(!$status(1) && $readOrder(1)['amount'] === '100.00', 'provider conflict leaves the order untouched');
    Db::name('plugin')->where('name', 'IdcsmartVoucher')->update(['status' => 0]);
    rejects(static function () use ($useVoucher, $grant) { $useVoucher(3, $grant); }, \InvalidArgumentException::class, 'order ownership checked');
    $useVoucher(1, $grant);
    check($status(1) === 'reserved', 'voucher checkout works with recommendation addon disabled');
    Db::name('plugin')->insert(['name' => 'SixRecommend', 'module' => 'addon', 'status' => 1, 'version' => '4.0.3']);
    $useVoucher(1, $grant);
    check($readOrder(1)['amount'] === '80.00' && Db::name('order_item')->where('order_id', 1)->where('type', 'manual')->count() === 1,
        'scope caps discount at the eligible item and same-order replay is idempotent');
    rejects(static function () use ($useVoucher, $grant) { $useVoucher(2, $grant); }, \InvalidArgumentException::class, 'reserved grant cannot be used on a second order');
    check(Checkout::validatePayment(1)['status'] === 200, 'native payment can proceed against verified amounts');
    Db::name('order_item')->where('order_id', 1)->where('type','manual')->update(['amount' => '-20.01']);
    check(Checkout::validatePayment(1)['status'] === 400, 'native payment rejects a changed discount line');
    Db::name('order_item')->where('order_id', 1)->where('type','manual')->update(['amount' => '-20.00']);

    $before = $readOrder(1);
    Db::transaction(static function () use ($before) {
        Db::$pdo->exec("UPDATE 'order' SET status='Cancelled' WHERE id=1");
        Checkout::returnUnused(['orders' => [$before]]);
        Checkout::returnUnused(['orders' => [$before]]);
    });
    check($status(1) === 'released' && (int) Grants::eligibleProgram($grant, 11)['end_at'] === $window['end_at'],
        'native cancellation releases the grant once without extending the validity window');

    OrderModel::$reportWrongAmount = true;
    rejects(static function () use ($useVoucher, $grant) { $useVoucher(2, $grant); }, \RuntimeException::class, 'failed native amount verification aborts the transaction');
    check($readOrder(2)['amount'] === '100.00' && Db::name('order_item')->where('order_id', 2)->where('type', 'manual')->count() === 0,
        'failed adjustment rolls back order, line and voucher state');
    OrderModel::$reportWrongAmount = false;
    $useVoucher(2, $grant);
    Db::name('order_tmp')->insert(['order_id' => 2]);
    Db::transaction(static function () use ($readOrder) {
        Checkout::returnUnused(['orders' => [$readOrder(2)]]);
    });
    check($status(2) === 'reserved', 'original payment attempt prevents unsupported automatic return');
    Db::$pdo->exec("UPDATE 'order' SET status='Paid',pay_time=123 WHERE id=2");
    Checkout::markPaid(2);
    Checkout::markPaid(2);
    Db::transaction(static function () use ($readOrder) {
        Checkout::returnUnused(['orders' => [$readOrder(2)]]);
    });
    check($status(2) === 'used' && Checkout::validateCredit(2)['status'] === 200,
        'paid voucher is consumed once and existing native balance actions keep their own checks');
    check(Checkout::validatePayment(3)['status'] === 200, 'ordinary orders are unaffected');

    $refundedProgram = Grants::create(['title' => 'Refunded before reconciliation', 'amount' => '1.00'] + $window);
    $refundedGrant = Grants::issue($refundedProgram, 11);
    $createOrder(6);
    $useVoucher(6, $refundedGrant);
    Db::$pdo->exec("UPDATE 'order' SET status='Refunded',pay_time=123 WHERE id=6");
    Checkout::sync();
    Checkout::sync();
    check($status(6) === 'used' && Grants::forClient(11, 1, 20, 'used')['total'] === 2,
        'refunded order consumes voucher when the paid event was missed');
    Schema::uninstall();
    check(true, 'a reconciled refund does not block voucher replacement');

    // More than one page of still-valid grants must remain reachable.
    $bulk = Db::$pdo->prepare('INSERT INTO addon_six_voucher_basic_program (id,title,face_cents,start_at,end_at,product_ids,created_at) VALUES (?,?,?,?,?,?,?)');
    $issued = Db::$pdo->prepare('INSERT INTO addon_six_voucher_basic_grant (program_id,client_id,active_order_id,issued_at) VALUES (?,11,NULL,?)');
    for ($id = 1000; $id < 1105; $id++) {
        $bulk->execute([$id,'Page '.$id,100,time()-60,time()+3600,'[]',time()]);
        $issued->execute([$id,time()]);
    }
    $page1 = Grants::forClient(11,1,100);
    $page2 = Grants::forClient(11,2,100);
    check($page1['total'] >= 105 && count($page1['list']) === 100 && count($page2['list']) >= 5,
        'all valid grants are reachable by pagination with a total count');
    $adminPage1 = Grants::programs(1,100,'Page');
    $adminPage2 = Grants::programs(2,100,'Page');
    check($adminPage1['total'] === 105 && count($adminPage1['list']) === 100
        && count($adminPage2['list']) === 5, 'administrator can filter and page all voucher programs');

    $expiredId = 1105;
    $bulk->execute([$expiredId,'Archived coupon',100,time()-7200,time()-3600,'[]',time()-7200]);
    $issued->execute([$expiredId,time()-7200]);
    $expiredGrant = (int) Db::$pdo->lastInsertId();
    $reservedProgram = Grants::create(['title'=>'Reserved coupon','amount'=>'1.00'] + $window);
    $reservedGrant = Grants::issue($reservedProgram,11);
    $createOrder(4);
    $useVoucher(4,$reservedGrant);
    $used = Grants::forClient(11,1,20,'used');
    $reserved = Grants::forClient(11,1,20,'reserved');
    $upcoming = Grants::forClient(11,1,20,'upcoming');
    $expired = Grants::forClient(11,1,20,'expired');
    $available = Grants::forClient(11,1,20,'available');
    check($used['total']===2 && (int)$used['list'][1]['grant_id']===$grant
        && $used['list'][1]['state']==='used' && (int)$used['list'][1]['active_order_id']===2
        && $reserved['total']===1 && (int)$reserved['list'][0]['grant_id']===$reservedGrant
        && $upcoming['total']===1 && (int)$upcoming['list'][0]['grant_id']===$futureGrant
        && $expired['total']===1 && (int)$expired['list'][0]['grant_id']===$expiredGrant
        && $available['total']===105,
        'customer can page distinct available, upcoming, expired, reserved and used grants with matching totals');
    $all = Grants::forClient(11,1,100,'all');
    $allPage2 = Grants::forClient(11,2,100,'all');
    check($all['total']===110 && count($all['list'])===100 && count($allPage2['list'])===10,
        'customer all-status pagination reaches historical grants');
    $activePrograms = Grants::programs(1,100,'Page','active');
    $expiredPrograms = Grants::programs(1,100,'Archived','expired');
    $upcomingPrograms = Grants::programs(1,100,'Future','upcoming');
    check($activePrograms['total']===105 && $expiredPrograms['total']===1
        && $expiredPrograms['list'][0]['state']==='expired' && $upcomingPrograms['total']===1,
        'administrator status plus keyword filters use matching totals');

    // No cancellation hook runs while V10 has the addon disabled.
    foreach (range(10, 15) as $id) {
        $createOrder($id);
        $programId = Grants::create(['title' => 'Offline '.$id, 'amount' => '2.00'] + $window);
        $grants[$id] = Grants::issue($programId, 11);
        $useVoucher($id, $grants[$id]);
    }
    Db::$pdo->exec("UPDATE 'order' SET status='Cancelled' WHERE id BETWEEN 10 AND 15;
        INSERT INTO order_tmp(order_id) VALUES(10);
        INSERT INTO 'transaction'(order_id) VALUES(11);
        UPDATE 'order' SET credit='1.00' WHERE id=12;
        UPDATE 'order' SET pay_time=123 WHERE id=13;
        UPDATE 'order' SET is_recycle=1 WHERE id=14;");
    Checkout::sync();
    Checkout::sync();
    check($status(15)==='released' && (int)Grants::eligibleProgram($grants[15],11)['end_at']===$window['end_at'],
        'missed cancellation is reconciled once on re-enable without extending the grant');
    foreach (range(10,14) as $id) {
        check($status($id)==='reserved', 'payment evidence or a recoverable order keeps grant '.$id.' reserved');
    }

    // An order can be deleted while the addon is disabled, bypassing both hooks.
    Db::$pdo->exec('DELETE FROM order_item WHERE order_id=4; DELETE FROM "order" WHERE id=4');
    Checkout::sync();
    check($status(4)==='reserved', 'missing order alone never returns the voucher');
    rejects([Schema::class, 'uninstall'], \RuntimeException::class, 'unresolved orphan blocks uninstall');
    $orphan = Checkout::pendingOrphans(1, 20);
    check($orphan['total']===1 && (int)$orphan['list'][0]['order_id']===4,
        'admin can find the orphan for manual review');
    $useId = (int) Db::name(Schema::USE)->where('order_id',4)->value('id');
    rejects(static function () use ($useId) { Checkout::resolveOrphan($useId,'released','',7); },
        \InvalidArgumentException::class, 'resolution needs a review note');
    Checkout::resolveOrphan($useId,'released','Confirmed no native payment after order deletion',7);
    Checkout::resolveOrphan($useId,'released','Confirmed no native payment after order deletion',7);
    check($status(4)==='released' && Db::name(Schema::GRANT)->where('id',$reservedGrant)->value('active_order_id')===null
        && (int)Db::name(Schema::REVIEW)->where('use_id',$useId)->value('admin_id')===7
        && Db::name(Schema::REVIEW)->where('use_id',$useId)->count()===1,
        'reviewed unpaid orphan is returned once with a durable audit record');
    rejects(static function () use ($useId) { Checkout::resolveOrphan($useId,'used','Changed mind',7); },
        \InvalidArgumentException::class, 'opposite resolution cannot override an audit record');
    foreach ([10,11] as $id) {
        Db::$pdo->exec('DELETE FROM "order" WHERE id='.$id);
        $held = (int)Db::name(Schema::USE)->where('order_id',$id)->value('id');
        rejects(static function () use ($held) { Checkout::resolveOrphan($held,'released','Verified no payment',7); },
            \InvalidArgumentException::class, 'payment evidence blocks manual return');
        Checkout::resolveOrphan($held,'used','Native payment evidence checked',7);
        check($status($id)==='used', 'admin may mark a vanished paid order consumed');
    }
    rejects(static function () { Checkout::resolveOrphan(99999,'used','Evidence reviewed',7); },
        \InvalidArgumentException::class, 'unknown application cannot be resolved');
}
