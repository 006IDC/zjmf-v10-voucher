<?php
namespace app\event\controller { class PluginAdminBaseController {} }
namespace app\admin\model {
    class AuthRuleModel {
        public static $rules = [];
        public function getAdminAuthRule($id) { return self::$rules; }
    }
}
namespace addon\six_voucher\service {
    class Schema { public static function enabled() { return false; } }
}
namespace {
    function json($data) { return $data; }
    function get_admin_id() { return 31; }
    function lang($key) { return $key; }
    require __DIR__.'/../six_voucher/controller/AdminController.php';
    $ctrl = new \addon\six_voucher\controller\AdminController();
    $roles = require __DIR__.'/../six_voucher/auth.php';
    foreach ([$roles[0]['auth_rule'], $roles[1]['auth_rule'], []] as $rules) {
        \app\admin\model\AuthRuleModel::$rules = $rules;
        foreach (['programs','create','issue','pendingOrphans','resolveOrphan'] as $method) {
            $answer = $ctrl->$method();
            $allowed = in_array(get_class($ctrl).'::'.$method, $rules, true);
            if ($answer['status'] !== 404 || ($answer['msg'] === 'permission_denied') === $allowed)
                throw new \Exception('permission mismatch '.$method);
        }
    }
    echo "PASS voucher action permissions and revocation\n";
}
