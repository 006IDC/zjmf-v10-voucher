<?php

namespace addon\six_voucher\service;

use app\common\model\OrderModel;
use think\facade\Db;

final class Checkout
{
    public const FIELD = 'six_voucher_id';

    /** Runs inside the host transaction that creates the order and its items. */
    public static function attach(array $event): void
    {
        $fields = $event['customfield'] ?? [];
        if (!is_array($fields) || !array_key_exists(self::FIELD, $fields)) {
            return;
        }
        Schema::assertCompatible();
        $grantId = filter_var($fields[self::FIELD], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $orderId = (int) ($event['id'] ?? 0);
        $order = self::order($orderId)->lock(true)->find();
        if (!$grantId || !self::isUnpaid($order) || (int) get_client_id(false) < 1 ||
            (int) $order['client_id'] !== (int) get_client_id(false) ||
            (int) get_client_id() !== (int) get_client_id(false)) {
            throw new \InvalidArgumentException('只有订单本人可对待付款的新购订单使用代金券');
        }

        $grant = Db::name(Schema::GRANT)->where('id', $grantId)->where('client_id', $order['client_id'])->lock(true)->find();
        if (!$grant) {
            throw new \InvalidArgumentException('代金券不可用');
        }
        $existing = self::useForOrder($orderId)->find();
        if ($existing && $existing['status'] === 'reserved' && (int) $existing['grant_id'] === $grantId &&
            (int) $grant['active_order_id'] === $orderId) {
            return;
        }
        if ($existing || $grant['active_order_id'] !== null) {
            throw new \InvalidArgumentException('订单或代金券已绑定');
        }

        $program = Grants::inWindow((int) $grant['program_id']);
        $productIds = json_decode($program['product_ids'], true, 512, JSON_THROW_ON_ERROR);
        $original = Amount::cents($order['amount']);
        if ($original !== Amount::cents($order['amount_unpaid']) || Amount::cents($order['credit']) !== 0) {
            throw new \InvalidArgumentException('订单金额已经变化');
        }
        [$item, $discount] = self::discount($orderId, $productIds, min((int) $program['face_cents'], $original - 1));
        $description = self::description($grantId);
        $result = (new OrderModel())->updateAmount([
            'id' => $orderId, 'order_item_id' => $item['id'], 'amount' => Amount::decimal(-$discount),
            'description' => $description,
        ]);
        $total = $original - $discount;
        $adjustment = self::items($orderId)->where('description', $description)->where('type', 'manual')->find();
        $saved = self::order($orderId)->find();
        if (($result['status'] ?? null) !== 200 || !$adjustment || (int) $adjustment['host_id'] !== (int) $item['host_id'] ||
            (int) $adjustment['product_id'] !== (int) $item['product_id'] ||
            Amount::cents($adjustment['amount']) !== -$discount || !$saved ||
            Amount::cents($saved['amount']) !== $total || Amount::cents($saved['amount_unpaid']) !== $total) {
            throw new \RuntimeException('未能核对原生订单抵扣');
        }

        Db::name(Schema::USE)->insert([
            'order_id' => $orderId, 'grant_id' => $grantId, 'item_id' => $adjustment['id'],
            'status' => 'reserved', 'order_cents' => $total, 'discount_cents' => $discount, 'created_at' => time(),
        ]);
        Db::name(Schema::GRANT)->where('id', $grantId)->update(['active_order_id' => $orderId]);
    }

    public static function validatePayment(int $orderId): array
    {
        if (!self::useForOrder($orderId)->find()) {
            return ['status' => 200];
        }
        try {
            OrderGate::hold($orderId);
            $use = self::useForOrder($orderId)->find();
            $order = self::order($orderId)->find();
            $line = self::items($orderId)->where('id', $use['item_id'])->where('type', 'manual')->find();
            if (!self::isUnpaid($order) || $use['status'] !== 'reserved' || !$line ||
                $line['description'] !== self::description((int) $use['grant_id']) ||
                Amount::cents($line['amount']) !== -(int) $use['discount_cents'] ||
                Amount::cents($order['amount']) !== (int) $use['order_cents'] ||
                Amount::cents($order['amount_unpaid']) + Amount::cents($order['credit']) !== (int) $use['order_cents']) {
                throw new \InvalidArgumentException('原订单或抵扣金额已变更，请取消后重新结算');
            }
            return ['status' => 200];
        } catch (\InvalidArgumentException $error) {
            return ['status' => 400, 'msg' => $error->getMessage()];
        }
    }

    public static function validateCredit(int $orderId): array
    {
        if (in_array(self::order($orderId)->value('status'), ['Paid', 'Refunded'], true)) {
            return ['status' => 200];
        }
        return self::validatePayment($orderId);
    }

    public static function protectAdjustment(int $orderId): array
    {
        return self::useForOrder($orderId)->where('status', 'reserved')->find()
            ? ['status' => 400, 'msg' => '含代金券订单请取消后重新结算']
            : ['status' => 200];
    }

    public static function markPaid(int $orderId): void
    {
        if (in_array(self::order($orderId)->value('status'), ['Paid', 'Refunded'], true)) {
            self::useForOrder($orderId)->where('status', 'reserved')->update(['status' => 'used']);
        }
    }

    /** The core holds the order row lock while notifying cancel/delete. */
    public static function returnUnused(array $event): void
    {
        foreach ($event['orders'] ?? [] as $before) {
            $orderId = (int) $before['id'];
            $use = self::useForOrder($orderId)->where('status', 'reserved')->lock(true)->find();
            if (!$use) {
                continue;
            }
            OrderGate::hold($orderId);
            if ($before['type'] !== 'new' || !in_array($before['status'], ['Unpaid', 'Cancelled'], true) ||
                (int) $before['pay_time'] || Amount::cents($before['credit']) !== 0 ||
                Db::name('order_tmp')->where('order_id', $orderId)->find() ||
                Db::name('transaction')->where('order_id', $orderId)->find()) {
                continue;
            }
            self::useForOrder($orderId)->where('status', 'reserved')->update(['status' => 'released']);
            Db::name(Schema::GRANT)->where('id', $use['grant_id'])->where('active_order_id', $orderId)
                ->update(['active_order_id' => null]);
        }
    }

    public static function sync(): void
    {
        $uses = Db::name(Schema::USE)->alias('v')->join('order o', 'o.id=v.order_id')
            ->where('v.status', 'reserved')->whereIn('o.status', ['Paid', 'Refunded'])
            ->limit(100)->column('v.order_id');
        foreach ($uses as $orderId) {
            self::markPaid((int) $orderId);
        }

        // Disabled addons miss V10's cancellation event. Filter before limiting
        // so unresolved payments cannot crowd out later, releasable orders.
        $cancelled = Db::name(Schema::USE)->alias('v')->join('order o', 'o.id=v.order_id')
            ->leftJoin('order_tmp p', 'p.order_id=o.id')->leftJoin('transaction t', 't.order_id=o.id')
            ->where('v.status', 'reserved')->where('o.status', 'Cancelled')->where('o.type', 'new')
            ->where('o.is_recycle', 0)->where('o.pay_time', 0)->where('o.credit', '0.00')
            ->whereNull('p.id')->whereNull('t.id')->order('v.id')->limit(100)->column('v.order_id');
        foreach ($cancelled as $id) {
            try {
                Db::transaction(static function () use ($id) {
                    $order = self::order((int) $id)->where('status', 'Cancelled')->where('is_recycle', 0)
                        ->lock(true)->find();
                    if ($order) {
                        self::returnUnused(['orders' => [$order]]);
                    }
                });
            } catch (\InvalidArgumentException $busy) {
                // A concurrent payment owns this order. Retry on the next tick.
                continue;
            }
        }
    }

    /** Only vanished orders need manual review; an absent row proves neither payment nor cancellation. */
    public static function pendingOrphans(int $page, int $limit): array
    {
        $page = max(1, $page);
        $limit = min(100, max(1, $limit));
        $query = Db::name(Schema::USE)->alias('v')->leftJoin('order o', 'o.id=v.order_id')
            ->join(Schema::GRANT.' g', 'g.id=v.grant_id')
            ->where('v.status', 'reserved')->whereNull('o.id');
        return [
            'total' => (clone $query)->count(),
            'list' => $query->field('v.id,v.order_id,v.grant_id,v.discount_cents,v.created_at,g.client_id')
                ->order('v.id')->page($page, $limit)->select()->toArray(),
        ];
    }

    /** An administrator resolves an orphan only after checking the original payment record. */
    public static function resolveOrphan(int $useId, string $decision, string $note, int $adminId): array
    {
        $note = trim($note);
        if ($useId < 1 || $adminId < 1 || !in_array($decision, ['used', 'released'], true) ||
            $note === '' || strlen($note) > 500) {
            throw new \InvalidArgumentException('请选择处理结果并填写不超过 500 字节的核对依据');
        }
        return Db::transaction(static function () use ($useId, $decision, $note, $adminId) {
            $use = Db::name(Schema::USE)->where('id', $useId)->lock(true)->find();
            if (!$use) {
                throw new \InvalidArgumentException('待核记录不存在');
            }
            $review = Db::name(Schema::REVIEW)->where('use_id', $useId)->find();
            if ($review) {
                if ($review['decision'] === $decision && $review['note'] === $note &&
                    (int) $review['admin_id'] === $adminId && $use['status'] === $decision) {
                    return ['status' => $decision, 'review_id' => (int) $review['id']];
                }
                throw new \InvalidArgumentException('此订单已有核对结论，不可重复修改');
            }
            if ($use['status'] !== 'reserved' || self::order((int) $use['order_id'])->find()) {
                throw new \InvalidArgumentException('订单状态已变化，请刷新后按原订单流程处理');
            }
            $grant = Db::name(Schema::GRANT)->where('id', $use['grant_id'])->lock(true)->find();
            if (!$grant || (int) $grant['active_order_id'] !== (int) $use['order_id']) {
                throw new \InvalidArgumentException('代金券绑定已变化，请先核对');
            }
            if ($decision === 'released') {
                $orderId = (int) $use['order_id'];
                if (Db::name('order_tmp')->where('order_id', $orderId)->find() ||
                    Db::name('transaction')->where('order_id', $orderId)->find() ||
                    Db::name('order_item')->where('order_id', $orderId)->find()) {
                    throw new \InvalidArgumentException('仍有订单或付款痕迹，不能退回代金券');
                }
            }
            $changed = Db::name(Schema::USE)->where('id', $useId)->where('status', 'reserved')
                ->update(['status' => $decision]);
            if ($changed !== 1) {
                throw new \InvalidArgumentException('待核记录已变化，请刷新');
            }
            if ($decision === 'released') {
                $freed = Db::name(Schema::GRANT)->where('id', $use['grant_id'])
                    ->where('active_order_id', $use['order_id'])->update(['active_order_id' => null]);
                if ($freed !== 1) {
                    throw new \InvalidArgumentException('代金券绑定已变化，请刷新');
                }
            }
            $reviewId = Db::name(Schema::REVIEW)->insertGetId([
                'use_id' => $useId, 'decision' => $decision, 'note' => $note,
                'admin_id' => $adminId, 'decided_at' => time(),
            ]);
            return ['status' => $decision, 'review_id' => $reviewId];
        });
    }

    private static function discount(int $orderId, array $scope, int $limit): array
    {
        $potential = self::items($orderId)->where('type', 'host')->where('host_id', '>', 0)->order('id')->select()->toArray();
        $selected = [];
        $discount = 0;
        foreach ($potential as $item) {
            if ($scope && !in_array((int) $item['product_id'], $scope, true)) {
                continue;
            }
            $net = array_sum(array_map([Amount::class, 'cents'],
                self::items($orderId)->where('host_id', $item['host_id'])->column('amount')));
            $offer = min($limit, $net);
            if ($offer > $discount) {
                $discount = $offer;
                $selected = $item;
            }
        }
        if (!$selected) {
            throw new \InvalidArgumentException('本单没有符合代金券范围的可抵扣商品');
        }
        return [$selected, $discount];
    }

    private static function isUnpaid(?array $order): bool
    {
        return $order && $order['type'] === 'new' && $order['status'] === 'Unpaid' && !$order['is_recycle'] && !(int) $order['pay_time'];
    }

    private static function order(int $id)
    {
        return Db::name('order')->where('id', $id);
    }

    private static function items(int $id)
    {
        return Db::name('order_item')->where('order_id', $id);
    }

    private static function useForOrder(int $id)
    {
        return Db::name(Schema::USE)->where('order_id', $id);
    }

    private static function description(int $grantId): string
    {
        return '代金券抵扣 #'.$grantId;
    }
}
