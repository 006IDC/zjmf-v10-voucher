<?php

namespace addon\six_voucher\controller;

use addon\six_voucher\service\Grants;
use addon\six_voucher\service\Checkout;
use addon\six_voucher\service\Schema;
use app\event\controller\PluginAdminBaseController;

class AdminController extends PluginAdminBaseController
{
    protected function respond(callable $action)
    {
        if (!(int) get_admin_id()) return json(['status' => 401, 'msg' => '请先登录']);
        if (!Schema::enabled()) {
            return json(['status' => 404, 'msg' => '请登录并启用代金券']);
        }
        try {
            Schema::assertCompatible();
            return json(['status' => 200, 'data' => $action()]);
        } catch (\InvalidArgumentException $error) {
            return json(['status' => 400, 'msg' => $error->getMessage()]);
        } catch (\Throwable $error) {
            return json(['status' => 500, 'msg' => '处理失败，请稍后重试'], 500);
        }
    }

    public function programs() { return $this->respond(function () {
        return Grants::programs((int) $this->request->param('page', 1),
            (int) $this->request->param('limit', 20), trim((string) $this->request->param('keywords', $this->request->param('keyword', ''))),
            trim((string) $this->request->param('status', 'all')));
    }); }
    public function create() { return $this->respond(function () { return ['id' => Grants::create($this->request->param())]; }); }
    public function issue()
    {
        return $this->respond(function () {
            $programId = (int) $this->request->param('id');
            $clientId = filter_var($this->request->param('client_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($programId < 1 || !$clientId) {
                throw new \InvalidArgumentException('请选择代金券和有效的客户 ID');
            }
            return ['id' => Grants::issue($programId, $clientId)];
        });
    }

    public function pendingOrphans()
    {
        return $this->respond(function () {
            return Checkout::pendingOrphans((int) $this->request->param('page', 1),
                (int) $this->request->param('limit', 20));
        });
    }

    public function resolveOrphan()
    {
        return $this->respond(function () {
            return Checkout::resolveOrphan((int) $this->request->param('id'),
                trim((string) $this->request->param('decision', '')),
                trim((string) $this->request->param('note', '')), (int) get_admin_id());
        });
    }
}
