<?php
/** Synthetic, isolated V10 HTTP check. Creates 105 coupon programmes for client 1. */
declare(strict_types=1);
if (PHP_SAPI!=='cli' || count($argv)!==2) { fwrite(STDERR,"Usage: php tests/native_http.php /dev/shm/006idc-public-v10-remediation-20261210/10.7.5\n"); exit(2); }
$root=realpath($argv[1]); $base=rtrim((string)getenv('V10_TEST_BASE'),'/');
if ($root!=='/dev/shm/006idc-public-v10-remediation-20261210/10.7.5'
    || $base!=='http://127.0.0.1:18995'
    || !is_file($root.'/config.php') || !is_file($root.'/config/database.php')) {
    fwrite(STDERR,"Refusing non-isolated V10 root or HTTP origin\n"); exit(2);
}
$admin=(string)getenv('V10_TEST_ADMIN_JWT'); $client=(string)getenv('V10_TEST_CLIENT_JWT');
if (substr_count($admin,'.')!==2 || substr_count($client,'.')!==2) { fwrite(STDERR,"Isolated admin and client JWT environment variables required\n"); exit(2); }
require $root.'/config.php';
require $root.'/vendor/autoload.php';
$native=require $root.'/config/database.php'; $db=$native['connections']['mysql'];
$dbName=(string)$db['database']; $dbHost=(string)$db['hostname']; $dbPort=(string)$db['hostport'];
if (!preg_match('/^v10_public_[A-Za-z0-9_]+$/D',$dbName)
    || !in_array($dbHost,['127.0.0.1','localhost'],true)
    || (string)getenv('V10_TEST_DB_PORT')==='' || $dbPort!==(string)getenv('V10_TEST_DB_PORT')) {
    fwrite(STDERR,"Refusing database outside explicit isolated port and v10_public_* name\n"); exit(2);
}
$request=static function(string $method,string $path,string $jwt,?array $body=null) use($base):array {
    $url=$base.$path;
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>[
            'Authorization: Bearer '.$jwt,'Content-Type: application/json','Accept: application/json',
        ]]);
    if ($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR));
    $raw=curl_exec($ch); $http=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $data=is_string($raw)?json_decode($raw,true):null;
    if (!is_array($data)) throw new RuntimeException("Invalid JSON at {$method} {$path}, HTTP {$http}");
    return [$http,$data];
};
$ok=static function(array $response,string $label):array {
    [$http,$json]=$response;
    if ($http!==200 || (int)($json['status']??0)!==200) {
        $message=preg_replace('/[\x00-\x1F\x7F]/u',' ',(string)($json['msg']??''));
        throw new RuntimeException("{$label} failed: HTTP {$http}, API ".(int)($json['status']??0).', msg '.mb_substr($message,0,160));
    }
    return (array)($json['data']??[]);
};
$cents=static function($amount):int {
    if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]{1,2}))?$/D',(string)$amount,$m)) {
        throw new RuntimeException('Invalid native order money');
    }
    $value=(int)$m[2]*100+(int)str_pad($m[3]??'',2,'0');
    return $m[1]==='-'?-$value:$value;
};
try {
    $adminPath='/hgeihssx/v1/six_voucher_basic/programs';
    $clientPath='/console/v1/six_voucher_basic/available';
    if (getenv('V10_TEST_SCENARIO')==='checkout') {
        $other=(string)getenv('V10_TEST_OTHER_CLIENT_JWT');
        if (substr_count($other,'.')!==2) throw new RuntimeException('Second synthetic client JWT required for ownership check');
        $parentId=(int)getenv('V10_TEST_PARENT_PRODUCT_ID');
        $mixedId=(int)getenv('V10_TEST_MIXED_PRODUCT_ID');
        $parentOptions=json_decode((string)getenv('V10_TEST_PARENT_CONFIG_JSON'),true);
        $mixedOptions=json_decode((string)getenv('V10_TEST_MIXED_CONFIG_JSON'),true);
        if ($parentId<1 || $mixedId<1 || $parentId===$mixedId || !is_array($parentOptions)
            || !is_array($mixedOptions)) throw new RuntimeException('Explicit local product IDs and config JSON required');
        $cartPath='/console/v1/cart';
        $cart=$ok($request('GET',$cartPath,$client),'empty synthetic cart');
        if (!empty($cart['list'])) throw new RuntimeException('Synthetic client cart must start empty');
        $program=(int)$ok($request('POST',$adminPath,$admin,[
            'title'=>'native-checkout-'.bin2hex(random_bytes(5)),'amount'=>'1.00',
            'start_at'=>time()-60,'end_at'=>time()+86400,'product_ids'=>[$parentId],
        ]),'create scoped coupon')['id'];
        $grant=(int)$ok($request('POST',$adminPath.'/'.$program.'/issue',$admin,['client_id'=>1]),'issue scoped coupon')['id'];
        if ($program<1 || $grant<1) throw new RuntimeException('Checkout coupon IDs missing');
        $otherCart=$ok($request('GET',$cartPath,$other),'other synthetic cart');
        if (!empty($otherCart['list'])) throw new RuntimeException('Second synthetic client cart must start empty');
        $ok($request('POST',$cartPath,$other,['product_id'=>$parentId,'qty'=>1,
            'config_options'=>$parentOptions,'customfield'=>[]]),'other client add parent');
        $otherAvailable=$ok($request('GET',$clientPath,$other),'other client voucher cart snapshot');
        if (count($otherAvailable['cart']??[])!==1) throw new RuntimeException('Other client cart position missing');
        $otherCheckout=$request('POST','/console/v1/six_voucher_basic/checkout',$other,[
            'grant_id'=>$grant,'positions'=>[(int)$otherAvailable['cart'][0]['position']],
            'cart_version'=>$otherAvailable['cart_version']??'',
        ]);
        if ((int)($otherCheckout[1]['status']??0)!==400) throw new RuntimeException('Other client could use owner-only grant');
        $ok($request('DELETE',$cartPath.'/'.(int)$otherAvailable['cart'][0]['position'],$other),
            'remove own rejected-checkout cart item');
        $otherCart=$ok($request('GET',$cartPath,$other),'other synthetic cart after cleanup');
        if (!empty($otherCart['list'])) throw new RuntimeException('Rejected-checkout cart cleanup did not persist');
        $ok($request('POST',$cartPath,$client,['product_id'=>$parentId,'qty'=>2,
            'config_options'=>$parentOptions,'customfield'=>[]]),'add two parent units');
        $ok($request('POST',$cartPath,$client,['product_id'=>$mixedId,'qty'=>1,
            'config_options'=>$mixedOptions,'customfield'=>[]]),'add mixed product');
        $available=$ok($request('GET',$clientPath,$client),'voucher cart snapshot');
        $positions=[]; $counts=[];
        foreach (($available['cart']??[]) as $row) {
            $pid=(int)$row['product_id'];
            if ($pid===$parentId || $pid===$mixedId) {
                $positions[]=(int)$row['position']; $counts[$pid]=(int)$row['qty'];
            }
        }
        if (count($positions)!==2 || ($counts[$parentId]??0)!==2 || ($counts[$mixedId]??0)!==1
            || !is_string($available['cart_version']??null)) throw new RuntimeException('Native mixed cart snapshot differs');
        $checkoutPath='/console/v1/six_voucher_basic/checkout';
        $settled=$ok($request('POST',$checkoutPath,$client,[
            'grant_id'=>$grant,'positions'=>$positions,'cart_version'=>$available['cart_version'],
        ]),'native voucher checkout');
        $orderId=(int)($settled['order_id']??0);
        if ($orderId<1) throw new RuntimeException('Native checkout order ID missing');
        $prefix=(string)$db['prefix'];
        if (!preg_match('/^[A-Za-z0-9_]+$/D',$prefix)) throw new RuntimeException('Invalid native DB prefix');
        $pdo=new PDO('mysql:host='.$dbHost.';port='.$dbPort.';dbname='.$dbName.';charset='.$db['charset'],
            $db['username'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_TIMEOUT=>5]);
        $pdo->exec('SET SESSION TRANSACTION READ ONLY');
        $read=static function(string $sql,array $params=[])use($pdo):array {
            $q=$pdo->prepare($sql);$q->execute($params);return $q->fetch(PDO::FETCH_ASSOC)?:[];
        };
        $use=$read('SELECT * FROM '.$prefix.'addon_six_voucher_basic_use WHERE order_id=?',[$orderId]);
        $grantRow=$read('SELECT active_order_id FROM '.$prefix.'addon_six_voucher_basic_grant WHERE id=?',[$grant]);
        $order=$read('SELECT amount,amount_unpaid,status,client_id FROM '.$prefix.'order WHERE id=?',[$orderId]);
        $item=$read('SELECT amount,host_id,product_id,type FROM '.$prefix.'order_item WHERE id=?',[(int)($use['item_id']??0)]);
        $parentHosts=$read('SELECT COUNT(*) n FROM '.$prefix.'order_item WHERE order_id=? AND type=? AND product_id=?',[$orderId,'host',$parentId]);
        $mixedHosts=$read('SELECT COUNT(*) n FROM '.$prefix.'order_item WHERE order_id=? AND type=? AND product_id=?',[$orderId,'host',$mixedId]);
        if (($use['status']??'')!=='reserved' || (int)($use['discount_cents']??0)!==100
            || (int)($use['order_cents']??-1)!==$cents($order['amount']??'')
            || (int)($use['order_cents']??-1)!==$cents($order['amount_unpaid']??'')
            || (int)($grantRow['active_order_id']??0)!==$orderId || (int)($order['client_id']??0)!==1
            || ($order['status']??'')!=='Unpaid' || (int)($parentHosts['n']??0)!==2
            || (int)($mixedHosts['n']??0)!==1
            || ($item['type']??'')!=='manual' || (int)($item['product_id']??0)!==$parentId
            || (string)($item['amount']??'')!=='-1.00') {
            throw new RuntimeException('Native order items or voucher reservation mismatch');
        }
        $ok($request('DELETE','/console/v1/order/'.$orderId,$client),'cancel unpaid order');
        $useAfter=$read('SELECT status FROM '.$prefix.'addon_six_voucher_basic_use WHERE order_id=?',[$orderId]);
        $grantAfter=$read('SELECT active_order_id FROM '.$prefix.'addon_six_voucher_basic_grant WHERE id=?',[$grant]);
        if (($useAfter['status']??'')!=='released' || $grantAfter['active_order_id']!==null) {
            throw new RuntimeException('Cancelled native order did not return unused voucher');
        }
        echo json_encode(['result'=>'pass','scenario'=>'checkout','order_id'=>$orderId,
            'grant_id'=>$grant,'discount_cents'=>100,'parent_hosts'=>(int)$parentHosts['n'],
            'mixed_hosts'=>(int)$mixedHosts['n']],JSON_THROW_ON_ERROR),"\n";
        exit(0);
    }
    $beforeAdmin=$ok($request('GET',$adminPath.'?page=1&limit=1',$admin),'admin baseline');
    $beforeClient=$ok($request('GET',$clientPath.'?page=1&limit=1',$client),'client baseline');
    $adminTotal=(int)$beforeAdmin['total']; $clientTotal=(int)$beforeClient['vouchers']['total'];
    $marker='native-http-'.bin2hex(random_bytes(5)); $programIds=[]; $grantIds=[];
    for ($n=1;$n<=105;$n++) {
        $id=(int)$ok($request('POST',$adminPath,$admin,[
            'title'=>$marker.'-'.$n,'amount'=>'1.00','start_at'=>time()-60,'end_at'=>time()+86400,'product_ids'=>[],
        ]),'create coupon')['id'];
        if ($id<1) throw new RuntimeException('Coupon ID missing');
        $grant=(int)$ok($request('POST',$adminPath.'/'.$id.'/issue',$admin,['client_id'=>1]),'issue coupon')['id'];
        if ($grant<1) throw new RuntimeException('Grant ID missing');
        $programIds[]=$id; $grantIds[]=$grant;
    }
    $afterAdmin=$ok($request('GET',$adminPath.'?page=1&limit=25',$admin),'admin after');
    $afterClient=$ok($request('GET',$clientPath.'?page=1&limit=30',$client),'client after');
    if ((int)$afterAdmin['total']!==$adminTotal+105 || (int)$afterClient['vouchers']['total']!==$clientTotal+105) {
        throw new RuntimeException('Global pagination total did not increase by 105');
    }
    $seen=[]; $pages=(int)ceil((int)$afterClient['vouchers']['total']/30);
    for ($page=1;$page<=$pages;$page++) {
        $data=$ok($request('GET',$clientPath.'?page='.$page.'&limit=30',$client),'client page');
        foreach ($data['vouchers']['list']??[] as $row) $seen[(int)$row['grant_id']]=true;
    }
    foreach ($grantIds as $id) if (!isset($seen[$id])) throw new RuntimeException("Issued grant {$id} missing from client pagination");
    $seenPrograms=[]; $filteredTotal=null;
    for ($page=1;$page<=5;$page++) {
        $data=$ok($request('GET',$adminPath.'?page='.$page.'&limit=25&keywords='.rawurlencode($marker),$admin),'filtered admin page');
        $filteredTotal=(int)$data['total'];
        foreach ($data['list']??[] as $row) $seenPrograms[(int)$row['id']]=true;
    }
    if ($filteredTotal!==105 || count($seenPrograms)!==105 || array_diff($programIds,array_keys($seenPrograms))) {
        throw new RuntimeException('Filtered admin pagination did not return all 105 new programmes');
    }
    echo json_encode(['result'=>'pass','created'=>105,'client_total_before'=>$clientTotal,
        'client_total_after'=>(int)$afterClient['vouchers']['total'],'admin_total_after'=>(int)$afterAdmin['total']],JSON_THROW_ON_ERROR),"\n";
} catch (Throwable $e) {
    fwrite(STDERR,"native HTTP check failed: ".$e->getMessage()."\n"); exit(1);
}
