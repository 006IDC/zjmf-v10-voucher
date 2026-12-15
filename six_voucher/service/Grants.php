<?php

namespace addon\six_voucher\service;

use think\facade\Db;

final class Grants
{
    public static function create(array $input): int
    {
        $title = trim((string) ($input['title'] ?? ''));
        $cents = Amount::cents($input['amount'] ?? '');
        $start = filter_var($input['start_at'] ?? null, FILTER_VALIDATE_INT);
        $end = filter_var($input['end_at'] ?? null, FILTER_VALIDATE_INT);
        $products = $input['product_ids'] ?? [];
        if ($title === '' || mb_strlen($title) > 120 || $cents < 1 ||
            $start === false || $start < 1 || $end === false || $end <= max($start, time()) ||
            !is_array($products) || count($products) > 100) {
            throw new \InvalidArgumentException('请检查名称、金额、有效期和可用商品');
        }
        foreach ($products as $product) {
            if (filter_var($product, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                throw new \InvalidArgumentException('商品标识无效');
            }
        }
        $products = array_values(array_unique(array_map('intval', $products)));
        if ($products && Db::name('product')->whereIn('id', $products)->count() !== count($products)) {
            throw new \InvalidArgumentException('可用商品不存在');
        }
        return (int) Db::name(Schema::PROGRAM)->insertGetId([
            'title' => $title, 'face_cents' => $cents, 'start_at' => $start, 'end_at' => $end,
            'product_ids' => json_encode($products, JSON_THROW_ON_ERROR), 'created_at' => time(),
        ]);
    }

    public static function issue(int $programId, int $clientId): int
    {
        // Use the same client scope contract as the V10 client detail page.
        foreach ((array) hook('plugin_check_client_limit', ['client_id' => $clientId]) as $scope) {
            if ((int) ($scope['status'] ?? 0) === 400) {
                throw new \InvalidArgumentException('当前账号无权向该客户发放代金券');
            }
        }
        return Db::transaction(static function () use ($programId, $clientId) {
            $program = Db::name(Schema::PROGRAM)->where('id', $programId)->lock(true)->find();
            if (!$program || (int) $program['end_at'] <= time() ||
                !Db::name('client')->where('id', $clientId)->where('status', 1)->find()) {
                throw new \InvalidArgumentException('代金券已过期或客户不存在');
            }
            $grants = Db::name(Schema::GRANT)->where('program_id', $programId)->where('client_id', $clientId);
            $existing = $grants->value('id');
            return $existing ? (int) $existing : (int) Db::name(Schema::GRANT)->insertGetId([
                'program_id' => $programId, 'client_id' => $clientId, 'issued_at' => time(),
            ]);
        });
    }

    public static function eligibleProgram(int $grantId, int $clientId): array
    {
        $grant = Db::name(Schema::GRANT)->where('id', $grantId)->where('client_id', $clientId)->find();
        if (!$grant || $grant['active_order_id'] !== null) {
            throw new \InvalidArgumentException('代金券不可用');
        }
        return self::inWindow((int) $grant['program_id']);
    }

    public static function inWindow(int $programId): array
    {
        $program = Db::name(Schema::PROGRAM)->where('id', $programId)->find();
        if (!$program || (int) $program['start_at'] > time() || (int) $program['end_at'] <= time()) {
            throw new \InvalidArgumentException('代金券不在有效期内');
        }
        return $program;
    }

    public static function programs(int $page = 1, int $limit = 20, string $keyword = '', string $status = 'all'): array
    {
        if (!in_array($status, ['all', 'active', 'upcoming', 'expired'], true)) {
            throw new \InvalidArgumentException('活动状态无效');
        }
        [$page, $limit] = self::page($page, $limit);
        $query = Db::name(Schema::PROGRAM);
        $now = time();
        if ($keyword !== '') {
            $query->whereLike('title', '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_substr($keyword, 0, 120)).'%');
        }
        if ($status === 'active') $query->where('start_at', '<=', $now)->where('end_at', '>', $now);
        if ($status === 'upcoming') $query->where('start_at', '>', $now);
        if ($status === 'expired') $query->where('end_at', '<=', $now);
        $total = (clone $query)->count();
        $rows = $query->order('id', 'desc')->page($page, $limit)->select()->toArray();
        $list = array_map(static function ($row) use ($now) { return self::format($row, $now); }, $rows);
        $ids = [];
        foreach ($list as $program) {
            foreach ($program['product_ids'] as $id) $ids[(int) $id] = (int) $id;
        }
        $names = [];
        foreach (array_chunk($ids, 500) as $part) {
            foreach (Db::name('product')->whereIn('id', $part)->field('id,name')->select()->toArray() as $product) {
                $names[$product['id']] = $product['name'];
            }
        }
        foreach ($list as $i => $program) {
            $list[$i]['product_labels'] = array_map(static function ($id) use ($names) {
                return ($names[$id] ?? '商品已移除').' #'.$id;
            }, $program['product_ids']);
        }
        return ['list' => $list, 'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    public static function forClient(int $clientId, int $page = 1, int $limit = 20, string $status = 'available', ?int $grantId = null): array
    {
        if (!in_array($status, ['all', 'available', 'upcoming', 'expired', 'reserved', 'used'], true)) {
            throw new \InvalidArgumentException('代金券状态无效');
        }
        [$page, $limit] = self::page($page, $limit);
        $now = time();
        $query = Db::name(Schema::GRANT)->alias('g')->join(Schema::PROGRAM.' p', 'p.id=g.program_id')
            ->leftJoin(Schema::USE.' u', 'u.grant_id=g.id AND u.order_id=g.active_order_id')
            ->where('g.client_id', $clientId)->field('p.*,g.id grant_id,g.active_order_id,u.status use_status');
        if ($grantId !== null) $query->where('g.id', $grantId);
        if ($status === 'available') $query->whereNull('g.active_order_id')->where('p.start_at', '<=', $now)->where('p.end_at', '>', $now);
        if ($status === 'upcoming') $query->whereNull('g.active_order_id')->where('p.start_at', '>', $now);
        if ($status === 'expired') $query->whereNull('g.active_order_id')->where('p.end_at', '<=', $now);
        if ($status === 'reserved' || $status === 'used') $query->where('u.status', $status);
        $total = (clone $query)->count();
        $rows = $query->order('g.id', 'desc')->page($page, $limit)->select()->toArray();
        return ['list' => array_map(static function ($row) use ($now) { return self::format($row, $now); }, $rows),
            'total' => $total, 'page' => $page, 'limit' => $limit];
    }

    private static function page(int $page, int $limit): array
    {
        return [max(1, $page), max(1, min(100, $limit))];
    }

    private static function format(array $row, int $now): array
    {
        $row['amount'] = Amount::decimal((int) $row['face_cents']);
        $row['product_ids'] = json_decode($row['product_ids'], true, 512, JSON_THROW_ON_ERROR);
        if (isset($row['grant_id'])) {
            if ($row['active_order_id'] !== null) {
                $row['state'] = in_array($row['use_status'], ['reserved', 'used'], true)
                    ? $row['use_status'] : 'unavailable';
            } else {
                $row['state'] = (int) $row['end_at'] <= $now ? 'expired'
                    : ((int) $row['start_at'] > $now ? 'upcoming' : 'available');
            }
            unset($row['use_status']);
        } else {
            $row['state'] = (int) $row['end_at'] <= $now ? 'expired'
                : ((int) $row['start_at'] > $now ? 'upcoming' : 'active');
        }
        unset($row['face_cents']);
        return $row;
    }
}
