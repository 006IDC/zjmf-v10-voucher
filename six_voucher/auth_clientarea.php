<?php
return [['title' => 'six_voucher_client', 'url' => 'index', 'child' => [
    ['title' => 'six_voucher_client', 'url' => '', 'auth_rule' => ['VouchersController::available', 'VouchersController::checkout'],
        'auth_rule_title' => ['six_voucher_list', 'six_voucher_checkout']],
]]];
