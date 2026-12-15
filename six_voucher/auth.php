<?php
$controller = 'addon\\six_voucher\\controller\\AdminController::';
return [
    ['title' => 'nav_plugin_addon_six_voucher', 'url' => 'index', 'description' => '查看与发放代金券',
        'parent' => 'auth_plugin', 'auth_rule' => [$controller.'programs', $controller.'create', $controller.'issue']],
    ['title' => '代金券异常订单核对', 'url' => 'index', 'description' => '查看并人工结案已删除订单的代金券',
        'parent' => 'auth_plugin', 'auth_rule' => [$controller.'pendingOrphans', $controller.'resolveOrphan']],
];
