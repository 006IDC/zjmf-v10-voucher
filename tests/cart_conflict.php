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
        public function settle() { self::$calls++; return ['status' => 410]; }
    }
}
namespace app\home\validate {
    class CartValidate {
        public function scene($scene) { return $this; }
        public function check($data) { return true; }
    }
}
namespace think\facade { class Db { public static function transaction($fn) { return $fn(); } } }
namespace addon\six_voucher\service {
    class Schema {
        public static function enabled() { return true; }
        public static function assertCompatible() {}
    }
    class Grants {
        public static function forClient(...$args) { return $args; }
        public static function eligibleProgram() {}
    }
    class Checkout { const FIELD = 'grant'; }
}
namespace {
    use app\home\model\CartModel;
    require __DIR__ . '/../six_voucher/controller/clientarea/VouchersController.php';
    function get_client_id() { return 1; }
    function json($value) { return $value; }
    function request() { return $GLOBALS['controller']->request; }
    $controller = new addon\six_voucher\controller\clientarea\VouchersController();
    $controller->request = new class {
        public $params = [];
        public function param($key, $default = null) { return $this->params[$key] ?? $default; }
    };
    $data = $controller->available()['data'];
    if (array_map('boolval', array_column($data['cart'], 'voucher_hint')) !== [true, false, false]) {
        throw new RuntimeException('Only generic exclusions may block a line');
    }
    request()->params = ['cart_version' => $data['cart_version'], 'grant_id' => 1, 'positions' => [0, '1']];
    $result = $controller->checkout();
    if ($result['status'] !== 400 || strpos($result['msg'], '代金券') === false || CartModel::$calls) {
        throw new RuntimeException('Reject mixed selection before settling');
    }
    request()->params['positions'] = ['1'];
    if ($controller->checkout()['status'] !== 410 || CartModel::$calls !== 1) {
        throw new RuntimeException('An unrelated plugin field must not block native checkout');
    }
    request()->params['positions'] = [2];
    if ($controller->checkout()['status'] !== 410 || CartModel::$calls !== 2) {
        throw new RuntimeException('Ordinary lines still settle');
    }
    request()->params = ['grant_id'=>'73', 'status'=>'all'];
    if ($controller->available()['data']['vouchers'] !== [1, 1, 20, 'all', 73]) {
        throw new RuntimeException('Confirmation must use the requested grant and the logged-in client');
    }
    echo "PASS cart conflict\n";
}
