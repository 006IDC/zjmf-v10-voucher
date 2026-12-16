const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../six_voucher/template/clientarea/js-index.js'), 'utf8');
for (const view of ['pc', 'mobile']) {
  const html = fs.readFileSync(path.join(__dirname, `../six_voucher/template/clientarea/${view}/default/index.html`), 'utf8');
  assert.match(html, /href="\/finance\.htm"/, 'native finance link must resolve from site root');
  assert.match(html, /v-if="checkoutUncertain"[^>]*><a href="\/finance\.htm"/, 'unknown checkout must retain a direct bill lookup');
  assert.doesNotMatch(html, /href="(?:\.\/)?[^/"#?]+\.htm"/, 'relative native page links break below /plugin/:id/');
  const version = require('../docs/RELEASE-ASSETS.json').version.slice(1);
  assert.ok(html.includes(`js-index.js?v=${version}"`), 'upgraded page must refresh its client script');
  assert.doesNotMatch(html, /voucher_hint|voucher_excluded_positions/);
  assert.match(html, /v-model="positions"[^>]*:disabled="busy \|\| loading"/, 'only lock cart selection while loading or submitting');
  assert.match(html, /v-model="voucher" :disabled="busy \|\| loading"/, 'voucher selection must lock during checkout');
  assert.match(html, /v-model="status" @change="filter" :disabled="busy"/, 'filter must lock during checkout');
  assert.match(html, /v-model="status"/, 'client must expose voucher status filter');
  assert.match(html, /v-if="loading"/, 'refresh state must be visible on both client layouts');
}
let activeView;
function Vue(options) {
  assert.equal(options.el, '#voucher-client');
  assert.equal(this.lang, fixtureLang, 'native topMenu requires Vue.prototype.lang');
  assert.equal(Boolean(options.components.asideMenu), activeView === 'pc');
  assert.equal(Boolean(options.components.topMenu), activeView === 'pc');
}
const fixtureLang = {subaccount_text56: 'Synthetic account'};
const document = {readyState: 'complete', querySelector: selector => selector === '#voucher-client' ? {} : null};
const globals = {Vue, document, window: {lang: fixtureLang}, Axios: () => {}};
for (const view of ['pc', 'mobile']) {
  activeView = view;
  const env = view === 'pc' ? {...globals, asideMenu: {}, topMenu: {}} : globals;
  vm.runInNewContext(source, env);
}
console.log('Native voucher shell language context: PASS');

async function exerciseClientState() {
  let client;
  const pending = [];
  function VueState(options) {
    client = Object.assign({}, options.data, options.methods);
    client.usable = () => options.computed.usable.call(client);
  }
  VueState.prototype = {};
  const AxiosState = config => new Promise((resolve, reject) => {
    pending.push({config, resolve, reject});
  });
  vm.runInNewContext(source, {Vue: VueState, document, window: {lang: fixtureLang},
    Axios: AxiosState, Date: {now: () => 360000}});
  const available = {state: 'available', active_order_id: null, start_at: 1, end_at: 60};
  const first = client.load();
  client.status = 'used';
  const second = client.filter();
  assert.equal(pending.length, 2);
  pending[1].resolve({data: {status: 200, data: {
    vouchers: {list: [{state: 'used'}], total: 1}, cart: [], cart_version: 'used-cart'
  }}});
  await second;
  pending[0].resolve({data: {status: 200, data: {
    vouchers: {list: [available], total: 1}, cart: [], cart_version: 'old-cart'
  }}});
  await first;
  assert.equal(client.status, 'used');
  assert.equal(client.vouchers[0].state, 'used', 'late available response must not replace used filter');
  assert.equal(client.version, 'used-cart', 'late response must not replace current cart version');

  const superseded = client.load();
  client.status = 'available';
  const current = client.filter();
  pending[3].resolve({data: {status: 200, data: {
    vouchers: {list: [available], total: 1}, cart: [], cart_version: 'current-cart'
  }}});
  await current;
  pending[2].reject(new Error('old request failed'));
  await superseded;
  assert.equal(client.error, '', 'old failed request must not clear current results');
  assert.equal(client.version, 'current-cart');

  assert.equal(client.usable().length, 1, 'server-available voucher remains selectable with a fast device clock');

  client.cart = [{position: 0, name: 'Previous product'}];
  client.version = 'previous-cart';
  client.positions = [0];
  client.voucher = 7;
  client.total = 9;
  const refreshing = client.load();
  assert.equal(client.loading, true);
  assert.equal(client.cart.length, 0, 'refresh must hide previous cart while a new version loads');
  assert.equal(client.version, '', 'refresh must invalidate the previous cart version');
  assert.equal(client.total, 0, 'refresh must hide totals from the previous filter');
  assert.equal(client.positions.length, 0, 'refresh must clear previous product selection');
  client.positions = [0];
  client.voucher = 7;
  client.version = 'previous-cart';
  await client.checkout();
  assert.equal(pending.length, 5, 'checkout must remain blocked while the current cart loads');
  pending[4].resolve({data: {status: 200, data: {
    vouchers: {list: [available], total: 1}, cart: [{position: 0, name: 'Different product'}], cart_version: 'different-cart'
  }}});
  await refreshing;
  assert.equal(client.loading, false);
  assert.equal(client.positions.length, 0, 'new product at the same position remains unselected');
  assert.equal(client.voucher, '', 'new cart cannot inherit an old voucher selection');
  assert.equal(client.version, 'different-cart');
  assert.equal(client.cart[0].name, 'Different product');

  client.total = 9;
  const failing = client.load();
  pending[5].reject(new Error('request failed'));
  await failing;
  assert.equal(client.loading, false);
  assert.equal(client.total, 0, 'failed refresh must not leave a total from the old filter');
}

async function exerciseUncertainCheckout() {
  for (const linked of [true, false]) {
    for (const failure of ['network', 'empty']) {
    let client;
    let posts = 0;
    const calls = [];
    function VueState(options) { client = Object.assign({}, options.data, options.methods); }
    VueState.prototype = {};
    const AxiosState = async config => {
      calls.push(config);
      if (config.method === 'post') {
        posts++;
        if (failure === 'network') throw new Error('Network Error');
        return {data: {status: 200, data: {}}};
      }
      assert.equal(config.url, '/six_voucher_basic/available');
      assert.equal(config.params.grant_id, 7);
      assert.equal(config.params.status, 'all');
      return {data: {status: 200, data: {vouchers: {list: linked ?
        [{grant_id: 7, state: 'reserved', active_order_id: 91}] : [], total: linked ? 1 : 0}}}};
    };
    vm.runInNewContext(source, {Vue: VueState, document,
      window: {lang: fixtureLang, confirm: () => true}, Axios: AxiosState});
    client.version = 'cart-v1'; client.voucher = 7; client.positions = [0];
    await client.checkout();
    assert.equal(calls.length, 2, 'lost checkout response must query the exact grant');
    assert.equal(client.version, '', 'lost response must invalidate stale cart version');
    assert.equal(client.checkoutUncertain, true);
    assert.match(client.error, linked ? /订单 #91.*核对/ : /结果未知.*核账/);
    await client.checkout();
    assert.equal(posts, 1, 'lost response must not allow blind repeat submission');
    }
  }
}

async function exercisePageFailure() {
  let client;
  const requests = [];
  function VueState(options) { client = Object.assign({}, options.data, options.methods); }
  VueState.prototype = {};
  vm.runInNewContext(source, {Vue: VueState, document, window: {lang: fixtureLang},
    Axios: config => new Promise((resolve, reject) => requests.push({config, resolve, reject}))});
  const initial = client.load();
  requests[0].resolve({data: {status: 200, data: {vouchers: {list: [{grant_id: 1}], total: 21}, cart: [], cart_version: 'v1'}}});
  await initial;
  const failed = client.turn(1);
  requests[1].reject(new Error('offline'));
  await failed;
  assert.equal(client.page, 1, 'failed page must not strand the user on an empty page');
  assert.equal(client.vouchers[0].grant_id, 1, 'last displayed voucher remains visible');
  assert.equal(client.version, '', 'stale checkout is not available after a failed read');
  const retry = client.turn(1);
  assert.equal(requests[2].config.params.page, 2);
  requests[2].resolve({data: {status: 200, data: {vouchers: {list: [{grant_id: 2}], total: 21}, cart: [], cart_version: 'v2'}}});
  await retry;
  assert.equal(client.page, 2);
  const emptied = client.load();
  requests[3].resolve({data: {status: 200, data: {vouchers: {list: [], total: 20}, cart: [], cart_version: 'v3'}}});
  await new Promise(setImmediate);
  assert.equal(requests[4].config.params.page, 1);
  requests[4].resolve({data: {status: 200, data: {vouchers: {list: [{grant_id: 1}], total: 20}, cart: [], cart_version: 'v4'}}});
  await emptied;
  assert.equal(client.page, 1);
}

async function exerciseSelectionChangedDuringCheckout() {
  let client;
  let rejectPost;
  const calls = [];
  function VueState(options) { client = Object.assign({}, options.data, options.methods); }
  VueState.prototype = {};
  const AxiosState = config => {
    calls.push(config);
    if (config.method === 'post') return new Promise((_, reject) => { rejectPost = reject; });
    return Promise.resolve({data: {status: 200, data: {vouchers: {
      list: [{grant_id: 7, state: 'reserved', active_order_id: 91}], total: 1},
      cart: [], cart_version: 'new-cart'}}});
  };
  vm.runInNewContext(source, {Vue: VueState, document,
    window: {lang: fixtureLang, confirm: () => true}, Axios: AxiosState});
  client.version = 'cart-v1'; client.voucher = 7; client.positions = [0];
  client.total = 60;
  const checkout = client.checkout();
  client.voucher = 8;
  client.status = 'all';
  await client.filter();
  await client.turn(1);
  await client.load();
  await client.checkout();
  assert.equal(calls.length, 1, 'filter, pagination, refresh and repeat checkout must wait');
  rejectPost(new Error('Network Error'));
  await checkout;
  assert.equal(calls.length, 2);
  assert.equal(calls[0].data.grant_id, 7);
  assert.equal(calls[1].params.grant_id, 7, 'lost response must query submitted grant');
  assert.match(client.error, /订单 #91/);
  assert.equal(client.checkoutUncertain, true);
}

Promise.all([exerciseClientState(), exerciseUncertainCheckout(), exerciseSelectionChangedDuringCheckout(), exercisePageFailure()]).then(() => console.log('Voucher client state: PASS')).catch(error => {
  console.error(error);
  process.exitCode = 1;
});
