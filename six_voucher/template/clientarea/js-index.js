(() => {
  'use strict';

  async function request(method, path, data) {
    let response;
    try {
      response = await Axios({method, url: '/six_voucher_basic/' + path,
        ...(method === 'get' ? {params: data} : {data})});
    } catch (error) {
      if (!error.response || Number(error.response.status) >= 500) error.indeterminate = true;
      throw error;
    }
    const result = response && response.data;
    if (!result || typeof result !== 'object' || Number(response.status) >= 500 || Number(result.status) >= 500) {
      const error = new Error('请求结果未知，请刷新核对');
      error.indeterminate = true;
      throw error;
    }
    if (Number(result.status) !== 200) throw new Error(result.msg || '操作失败');
    return result.data;
  }

  function mount() {
    if (!document.querySelector('#voucher-client')) return;
    const components = {};
    if (typeof asideMenu !== 'undefined') components.asideMenu = asideMenu;
    if (typeof topMenu !== 'undefined') components.topMenu = topMenu;
    Vue.prototype.lang = window.lang || {};
    new Vue({
      el: '#voucher-client',
      components,
      data: {vouchers: [], status: 'available', page: 1, limit: 20, total: 0, cart: [], version: '', voucher: '', positions: [], order: null, busy: false, loading: false, error: '', checkoutUncertain: false, loadSequence: 0},
      computed: {
        usable() {
          return this.vouchers.filter(row => row.state === 'available' && !row.active_order_id);
        }
      },
      created() { this.load(); },
      methods: {
        async load(afterCheckout, target) {
          if (this.busy && afterCheckout !== true) return;
          const sequence = ++this.loadSequence;
          this.loading = true;
          this.error = '';
          this.checkoutUncertain = false;
          this.voucher = '';
          this.positions = [];
          if (!target) { this.vouchers = []; this.total = 0; }
          const page = target || this.page;
          this.cart = [];
          this.version = '';
          try {
            const data = await request('get', 'available', {page, limit: this.limit, status: this.status});
            if (sequence !== this.loadSequence) return;
            const last = Math.max(1, Math.ceil(data.vouchers.total / this.limit));
            if (page > last) return this.load(afterCheckout, last);
            this.page = page;
            this.voucher = '';
            this.positions = [];
            this.vouchers = data.vouchers.list;
            this.total = data.vouchers.total;
            this.cart = data.cart;
            this.version = data.cart_version;
          } catch (error) {
            if (sequence !== this.loadSequence) return;
            this.voucher = '';
            this.positions = [];
            this.cart = [];
            this.version = '';
            this.error = error.response?.data?.msg || error.message;
          } finally {
            if (sequence === this.loadSequence) this.loading = false;
          }
        },
        async turn(delta) {
          if (this.busy || this.loading) return;
          const next = this.page + delta;
          if (next < 1 || next > Math.ceil(this.total / this.limit)) return;
          await this.load(false, next);
        },
        async filter() { if (this.busy) return; this.page = 1; await this.load(); },
        state(row) {
          return {available: '可用', upcoming: '未开始', expired: '已过期',
            reserved: '待付款订单', used: '已使用', unavailable: '待核对'}[row.state] || '待核对';
        },
        date(value) { return new Date(Number(value) * 1000).toLocaleString(); },
        async checkout() {
          if (this.busy || this.loading || !this.version || !this.voucher || !this.positions.length ||
              !window.confirm('为选中的商品创建待付款订单？')) return;
          const grantId = this.voucher;
          const cartVersion = this.version;
          const positions = this.positions.slice();
          this.busy = true;
          this.error = '';
          this.checkoutUncertain = false;
          this.order = null;
          try {
            const order = await request('post', 'checkout', {
              grant_id: grantId, cart_version: cartVersion, positions
            });
            if (!order || !(Number(order.order_id) > 0)) {
              const uncertain = new Error('下单结果未知');
              uncertain.indeterminate = true;
              throw uncertain;
            }
            this.order = order;
            await this.load(true);
          } catch (error) {
            if (!error.indeterminate) { this.error = error.response?.data?.msg || error.message; return; }
            this.checkoutUncertain = true;
            this.version = '';
            this.voucher = '';
            this.positions = [];
            this.error = '下单结果未知，正在核对关联订单…';
            try {
              const data = await request('get', 'available', {grant_id: grantId, status: 'all', page: 1, limit: 1});
              const rows = data?.vouchers?.list || [];
              const exact = rows.find(row => Number(row.grant_id) === Number(grantId));
              if (exact && Number(exact.active_order_id) > 0 && ['reserved', 'used'].includes(exact.state)) {
                this.error = '已查到此代金券关联订单 #' + exact.active_order_id + '，请到订单页面核对金额和付款状态。';
              } else {
                this.error = '下单结果未知，请先到订单页面核账并刷新此页核对，暂勿重复下单。';
              }
            } catch (_) {
              this.error = '下单结果未知，关联订单暂无法核对。请先到订单页面核账并刷新此页，暂勿重复下单。';
            }
          }
          finally { this.busy = false; }
        }
      }
    });
  }

  if (document.readyState === 'complete') mount();
  else window.addEventListener('load', mount, {once: true});
})();
