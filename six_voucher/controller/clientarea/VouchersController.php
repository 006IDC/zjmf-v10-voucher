<?php

namespace addon\six_voucher\controller\clientarea;

use addon\six_voucher\service\Checkout;
use addon\six_voucher\service\Grants;
use addon\six_voucher\service\Schema;
use app\event\controller\PluginBaseController;
use app\home\model\CartModel;
use app\home\validate\CartValidate;
use think\facade\Db;

class VouchersController extends PluginBaseController
{
    protected function respond(callable $action)
    {
        $client = (int) get_client_id(false);
        if (!$client) return json(['status' => 401, 'msg' => '请先登录']);
        if ($client !== (int) get_client_id() || !Schema::enabled()) {
            return json(['status' => 404, 'msg' => '请使用本人主账户访问代金券']);
        }
        try {
            Schema::assertCompatible();
            return json($action($client));
        } catch (\InvalidArgumentException $error) {
            return json(['status' => 400, 'msg' => $error->getMessage()]);
        } catch (\Throwable $error) {
            return json(['status' => 500, 'msg' => '结算未完成，请刷新购物车后重试'], 500);
        }
    }

    public function available()
    {
        return $this->respond(static function (int $clientId) {
            $grantId = request()->param('grant_id', null);
            if ($grantId !== null) {
                $grantId = filter_var($grantId, FILTER_VALIDATE_INT, ['options' => ['min_range'=>1]]);
                if (!$grantId) throw new \InvalidArgumentException('代金券编号无效');
                return ['status' => 200, 'data' => ['vouchers' => Grants::forClient($clientId, 1, 20, 'all', $grantId)]];
            }
            $cart = (new CartModel())->indexCart()['list'];
            $items = [];
            foreach ($cart as $position => $item) {
                $items[] = ['position' => $position, 'product_id' => $item['product_id'],
                    'name' => $item['name'], 'qty' => $item['qty'],
                    'voucher_hint' => self::voucherHint($item, (int) $position)];
            }
            return ['status' => 200, 'data' => ['vouchers' => Grants::forClient($clientId,
                max(1, (int) request()->param('page', 1)), max(1, min(100, (int) request()->param('limit', 20))),
                trim((string) request()->param('status', 'available'))),
                'cart' => $items, 'cart_version' => self::cartVersion($cart)]];
        });
    }

    public function checkout()
    {
        return $this->respond(function (int $clientId) {
            $grant = filter_var($this->request->param('grant_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $positions = $this->request->param('positions', []);
            $version = $this->request->param('cart_version', '');
            $input = ['positions' => $positions];
            if (!$grant || !is_string($version) || !(new CartValidate())->scene('settle')->check($input)) {
                throw new \InvalidArgumentException('请选择代金券和购物车商品');
            }
            $cartModel = new CartModel();
            $cart = $cartModel->indexCart()['list'];
            if (!hash_equals(self::cartVersion($cart), $version)) {
                throw new \InvalidArgumentException('购物车已变更，请刷新后确认商品');
            }
            foreach ($positions as $position) {
                if (filter_var($position, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false ||
                    !array_key_exists($position, $cart)) {
                    throw new \InvalidArgumentException('购物车商品位置无效');
                }
                $hint = self::voucherHint($cart[$position], (int) $position);
                if ($hint !== '') {
                    throw new \InvalidArgumentException($hint);
                }
            }
            Grants::eligibleProgram($grant, $clientId);
            return Db::transaction(static function () use ($cartModel, $positions, $grant, $input) {
                // V10 runs the installed price adjustments in registration order. Append
                // this checkout to the same transaction, before the core saves the cart.
                $marker = bin2hex(random_bytes(16));
                $active = true;
                add_hook('after_order_create', static function ($event) use (&$active, $marker, $grant) {
                    if (!$active || ($event['customfield']['six_voucher_checkout'] ?? null) !== $marker) {
                        return;
                    }
                    $active = false;
                    Checkout::attach(['id' => $event['id'], 'customfield' => [Checkout::FIELD => $grant]]);
                });
                try {
                    $result = $cartModel->settle($positions, ['six_voucher_checkout' => $marker], $input);
                } finally {
                    $active = false;
                }
                if (($result['status'] ?? null) !== 200) {
                    return $result;
                }
                $orderId = (int) ($result['data']['order_id'] ?? 0);
                if (!Db::name(Schema::USE)->where('order_id', $orderId)->where('grant_id', $grant)->find()) {
                    throw new \RuntimeException('原生结算未保存代金券抵扣');
                }
                return $result;
            });
        });
    }

    private static function voucherHint(array $item, int $position): string
    {
        // V10 merges home_cart_index fields by product, including repeated items.
        $fields = (array) ($item['customfield'] ?? []);
        return in_array($position, (array) ($fields['voucher_excluded_positions'] ?? []), true)
            ? '该商品权益不能与代金券叠加，请单独结算' : '';
    }

    private static function cartVersion(array $cart): string
    {
        return hash('sha256', json_encode($cart, JSON_THROW_ON_ERROR));
    }
}
