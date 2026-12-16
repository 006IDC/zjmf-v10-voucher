<?php
namespace app\event\controller { class PluginBaseController { public $request; } }
namespace app\home\model {
    class CartModel {
        public static $calls = 0;
        public function indexCart() {
            $row = ['product_id' => 7, 'qty' => 1, 'name' => 'A',
                'customfield' => ['voucher_excluded_positions' => [0], 'community_group_buy_positions' => [1]]];
            return ['list' => [$row, $row, array_merge($row, ['customfield' => (object) []])]];
        }
        public function settle($positions, $custom) {
            self::$calls++;
            if (self::$calls < 4) return ['status' => 410];
            if (isset($custom['grant'])) throw new \RuntimeException('Voucher ran before native prices settled');
            $GLOBALS['net'] = 12480;
            $event = ['id' => 8, 'customfield' => $custom];
            foreach ($GLOBALS['listeners'] as $handler) $handler($event);
            if (empty($GLOBALS['checked'])) throw new \RuntimeException('Voucher not checked before native commit');
            $GLOBALS['lastEvent'] = $event;
            return ['status'=>200, 'data'=>['order_id'=>8,'amount'=>$GLOBALS['net']]];
        }
    }
}
namespace app\home\validate {
    class CartValidate {
        public function scene($scene) { return $this; }
        public function check($data) { return true; }
    }
}
namespace think\facade { class Db {
        public static function name($table) { return new self(); }
        public function where(...$args) { return $this; }
        public function find() { $GLOBALS['checked'] = true; return $GLOBALS['use'] ?? null; }
        public static function transaction($fn) { return $fn(); } } }
namespace addon\six_voucher\service {
    class Schema {
        const USE = 'usage';
        public static function enabled() { return true; }
        public static function assertCompatible() {}
    }
    class Grants {
        public static function forClient(...$args) { return $args; }
        public static function eligibleProgram() {}
    }
    class Checkout {
        const FIELD = 'grant';
        public static function attach($event) {
            if ($event['id'] !== 8 || $event['customfield']['grant'] !== 1 || $GLOBALS['net'] !== 12480) {
                throw new \RuntimeException('Unexpected checkout context');
            }
            $GLOBALS['net'] -= 1600;
            $GLOBALS['use'] = ['order_id'=>8,'grant_id'=>1,'order_cents'=>10880];
        }
    }
}
namespace {
    use app\home\model\CartModel;
    require __DIR__ . '/../six_voucher/controller/clientarea/VouchersController.php';
    $listeners = [];
    function add_hook($key, $listener) {
        if ($key !== 'after_order_create') throw new \RuntimeException('Expected native order event');
        $GLOBALS['listeners'][] = $listener;
    }
    function get_client_id() { return 1; }
    function json($value) { return $value; }
    function request() { return $GLOBALS['controller']->request; }
    $controller = new addon\six_voucher\controller\clientarea\VouchersController();
    $controller->request = new class {
        public $params = [];
        public function param($key, $default = null) { return $this->params[$key] ?? $default; }
    };
    $data = $controller->available()['data'];
    if (count($data['cart']) !== 3 || array_column($data['cart'], 'voucher_hint') !== []) {
        throw new RuntimeException('Cart flags must not change voucher selection');
    }
    request()->params = ['cart_version' => $data['cart_version'], 'grant_id' => 1, 'positions' => [3]];
    $result = $controller->checkout();
    if ($result['status'] !== 400 || CartModel::$calls) {
        throw new RuntimeException('Invalid cart position must still be rejected');
    }
    request()->params['positions'] = [0];
    if ($controller->checkout()['status'] !== 410 || CartModel::$calls !== 1) {
        throw new RuntimeException('A legacy exclusion must not prevent native checkout');
    }
    request()->params['positions'] = ['1'];
    if ($controller->checkout()['status'] !== 410 || CartModel::$calls !== 2) {
        throw new RuntimeException('An unrelated plugin field must not block native checkout');
    }
    request()->params['positions'] = [2];
    if ($controller->checkout()['status'] !== 410 || CartModel::$calls !== 3) {
        throw new RuntimeException('Ordinary lines still settle');
    }
    request()->params['positions'] = [0];
    $response = $controller->checkout();
    if (($response['data']['amount'] ?? null) !== 10880) throw new RuntimeException('Apply voucher once after ordinary discounts');
    foreach ($listeners as $listener) $listener($lastEvent);
    if ($net !== 10880) throw new RuntimeException('Checkout handler leaked into a later order');
    echo "PASS native discounts before one voucher, scoped to one checkout\n";
    request()->params = ['grant_id'=>'73', 'status'=>'all'];
    if ($controller->available()['data']['vouchers'] !== [1, 1, 20, 'all', 73]) {
        throw new RuntimeException('Confirmation must use the requested grant and the logged-in client');
    }
    echo "PASS cart conflict\n";
}
