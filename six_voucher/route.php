<?php

use think\facade\Route;

Route::group(DIR_ADMIN.'/v1/six_voucher_basic', static function () {
    foreach ([['GET', 'programs', 'programs'], ['POST', 'programs', 'create'], ['POST', 'programs/:id/issue', 'issue'],
        ['GET', 'pending-orphans', 'pendingOrphans'], ['POST', 'pending-orphans/:id/resolve', 'resolveOrphan']] as $route) {
        Route::rule($route[1], '\\addon\\six_voucher\\controller\\AdminController@'.$route[2], $route[0])
            ->append(['_plugin' => 'six_voucher', '_controller' => 'admin', '_action' => $route[2]]);
    }
})->middleware(\app\http\middleware\ParamFilter::class)->middleware(\app\http\middleware\CheckAdmin::class);

Route::group('console/v1/six_voucher_basic', static function () {
    foreach ([['GET', 'available', 'available'], ['POST', 'checkout', 'checkout']] as $route) {
        Route::rule($route[1], '\\addon\\six_voucher\\controller\\clientarea\\VouchersController@'.$route[2], $route[0])
            ->append(['_plugin' => 'six_voucher', '_controller' => 'vouchers', '_action' => $route[2]]);
    }
})->middleware(\app\http\middleware\ParamFilter::class)->middleware(\app\http\middleware\CheckHome::class);
