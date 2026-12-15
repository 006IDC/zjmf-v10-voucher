<?php

namespace addon\six_voucher\service;

use think\facade\Db;

final class OrderGate
{
    private static $locked = [];

    public static function hold(int $orderId): void
    {
        if (isset(self::$locked[$orderId])) {
            return;
        }
        $query = Db::name('order');
        $pdo = $query->getConnection()->getPdo();
        $database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        $key = hash('sha256', implode(':', ['voucher-basic', $database, $query->getTable(), $orderId]));
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$key]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new \InvalidArgumentException('订单正在处理，请稍后重试');
        }
        self::$locked[$orderId] = true;
        register_shutdown_function(static function () use ($pdo, $key) {
            try {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
            } catch (\PDOException $closedConnection) {
                // The server releases advisory locks when the connection closes.
            }
        });
    }
}
