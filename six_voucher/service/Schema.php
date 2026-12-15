<?php

namespace addon\six_voucher\service;

use think\facade\Db;

final class Schema
{
    public const PROGRAM = 'addon_six_voucher_basic_program';
    public const GRANT = 'addon_six_voucher_basic_grant';
    public const USE = 'addon_six_voucher_basic_use';
    public const REVIEW = 'addon_six_voucher_basic_review';

    public static function install(): void
    {
        self::assertSingleProvider();
        self::ensureTables();
    }

    public static function ensureTables(): void
    {
        self::assertVersion();
        $prefix = config('database.connections.mysql.prefix') ?: 'idcsmart_';
        if (!preg_match('/^[a-zA-Z0-9_]+$/D', $prefix)) {
            throw new \RuntimeException('无效数据库表前缀');
        }
        $tables = [
            self::PROGRAM => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\',
                title VARCHAR(120) NOT NULL COMMENT \'标题\', face_cents BIGINT UNSIGNED NOT NULL COMMENT \'代金券面额（分）\',
                start_at BIGINT UNSIGNED NOT NULL COMMENT \'生效时间\', end_at BIGINT UNSIGNED NOT NULL COMMENT \'截止时间\',
                product_ids TEXT NOT NULL COMMENT \'可用商品编号列表\', created_at BIGINT UNSIGNED NOT NULL COMMENT \'创建时间\'',
            self::GRANT => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\',
                program_id BIGINT UNSIGNED NOT NULL COMMENT \'活动编号\', client_id BIGINT UNSIGNED NOT NULL COMMENT \'客户编号\',
                active_order_id BIGINT UNSIGNED NULL COMMENT \'当前占用订单编号\', issued_at BIGINT UNSIGNED NOT NULL COMMENT \'发放时间\',
                UNIQUE KEY one_per_client(program_id,client_id), UNIQUE KEY one_per_order(active_order_id),
                KEY client_lookup(client_id,id)',
            self::USE => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\',
                grant_id BIGINT UNSIGNED NOT NULL COMMENT \'发券记录编号\', order_id BIGINT UNSIGNED NOT NULL COMMENT \'订单编号\',
                item_id BIGINT UNSIGNED NOT NULL COMMENT \'抵扣明细编号\', order_cents BIGINT UNSIGNED NOT NULL COMMENT \'订单金额（分）\',
                discount_cents BIGINT UNSIGNED NOT NULL COMMENT \'抵扣金额（分）\', status VARCHAR(16) NOT NULL COMMENT \'状态\',
                created_at BIGINT UNSIGNED NOT NULL COMMENT \'创建时间\', UNIQUE KEY one_application(order_id), KEY state(status,id)',
            self::REVIEW => 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY COMMENT \'记录编号\',
                use_id BIGINT UNSIGNED NOT NULL COMMENT \'用券记录编号\', decision VARCHAR(16) NOT NULL COMMENT \'审核决定\',
                note VARCHAR(500) NOT NULL COMMENT \'处理备注\', admin_id BIGINT UNSIGNED NOT NULL COMMENT \'管理员编号\',
                decided_at BIGINT UNSIGNED NOT NULL COMMENT \'决定时间\', UNIQUE KEY one_review(use_id)',
        ];
        foreach ($tables as $name => $columns) {
            Db::execute("CREATE TABLE IF NOT EXISTS `{$prefix}{$name}` ({$columns}) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
    }

    public static function enabled(): bool
    {
        return (int) Db::name('plugin')->where('module', 'addon')->where('name', 'SixVoucher')->value('status') === 1;
    }

    public static function assertCompatible(): void
    {
        self::assertVersion();
        self::assertSingleProvider();
    }

    private static function assertVersion(): void
    {
        if (version_compare((string) configuration('system_version'), '10.7.5', '<')) {
            throw new \InvalidArgumentException('代金券需要具有事务内订单事件的 V10 10.7.5 或以上');
        }
    }

    private static function assertSingleProvider(): void
    {
        if (Db::name('plugin')->where('module', 'addon')->where('status', 1)->where('name', 'IdcsmartVoucher')->find()) {
            throw new \InvalidArgumentException('请先停用其他代金券提供者');
        }
    }

    public static function uninstall(): void
    {
        if (Db::name(self::USE)->where('status', 'reserved')->find()) {
            throw new \RuntimeException('仍有待确认的代金券订单，处理后方可卸载');
        }
    }
}
