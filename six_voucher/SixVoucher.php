<?php

namespace addon\six_voucher;

use addon\six_voucher\service\Checkout;
use addon\six_voucher\service\Schema;
use app\common\lib\Plugin;

class SixVoucher extends Plugin
{
    public $noNav = true;
    public $info = [
        'name' => 'SixVoucher',
        'title' => 'V10 代金券',
        'description' => '固定金额券、定向发放和原生结算抵扣',
        'author' => '006IDC',
        'version' => '1.0.0',
    ];

    public function install() { Schema::install(); return true; }
    public function upgrade() { Schema::ensureTables(); return true; }
    public function uninstall() { Schema::uninstall(); return true; }
    public function afterOrderCreate($event) { Checkout::attach((array) $event); }
    public function beforeOrderPay($event) { return Checkout::validatePayment((int) ($event['order_id'] ?? 0)); }
    public function beforeOrderApplyCredit($event) { return Checkout::validateCredit((int) ($event['id'] ?? 0)); }
    public function beforeUpdateAmount($event) { return Checkout::protectAdjustment((int) ($event['id'] ?? 0)); }
    public function orderPaid($event) { Checkout::markPaid((int) ($event['id'] ?? 0)); }
    public function afterOrderCancelBeforeCommit($event) { Checkout::returnUnused((array) $event); }
    public function afterOrderDeleteBeforeCommit($event) { Checkout::returnUnused((array) $event); }
    public function minuteCron() { Checkout::sync(); }
}
