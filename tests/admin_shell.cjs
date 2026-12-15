const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../six_voucher/template/admin/js/index.js'), 'utf8');
const html = fs.readFileSync(path.join(__dirname, '../six_voucher/template/admin/index.html'), 'utf8');
assert.match(html, /v-if="programAccess"/);
assert.match(html, /v-if="orphanAccess"/);
assert.match(html, /v-if="programReady && !programs\.length"/);
assert.match(html, /v-if="orphanReady && !orphans\.length"/);

const ok = data => ({data: {status: 200, data}});
const denied = {data: {status: 404, msg: '无权限访问'}}; // V10 sends HTTP 200.
const programPage = {list: [{id: 8, title: 'Example'}], total: 1};
const orphanPage = {list: [{id: 3, order_id: 90, client_id: 7, grant_id: 12, discount_cents: 100}], total: 1};

async function mount(axios) {
  let view;
  function Vue(options) {
    view = this;
    Object.assign(this, options.data);
    for (const [key, method] of Object.entries(options.methods)) this[key] = method.bind(this);
    this.ready = options.created.call(this);
  }
  vm.runInNewContext(source, {Vue, comConfig:{}, comPagination:{}, Axios: axios, document: {
    readyState: 'complete', querySelector: () => ({})
  }, window: {confirm: () => true}});
  await view.ready;
  return view;
}

(async () => {
  const ordinary = await mount(({url}) => Promise.resolve(url.endsWith('programs') ? ok(programPage) : denied));
  assert.equal(ordinary.programAccess, true);
  assert.equal(ordinary.orphanAccess, false);
  assert.equal(ordinary.error, '', 'ordinary voucher admin must not see a false error');
  assert.equal(ordinary.programs.length, 1);

  const reviewer = await mount(({url}) => Promise.resolve(url.endsWith('programs') ? denied : ok(orphanPage)));
  assert.equal(reviewer.programAccess, false);
  assert.equal(reviewer.orphanAccess, true);
  assert.equal(reviewer.error, '', 'reviewer-only admin can use the review section');
  assert.equal(reviewer.orphans.length, 1);

  const failure = await mount(({url}) => Promise.resolve(url.endsWith('programs') ? denied :
    {data: {status: 500, msg: '暂时无法读取'}}));
  assert.equal(failure.orphanAccess, true);
  assert.equal(failure.orphanReady, false, 'failed load must not appear as an empty list');
  assert.match(failure.orphanLoadError, /暂时无法读取/);

  const programFailure = await mount(({url}) => Promise.resolve(url.endsWith('programs') ?
    {data: {status: 500, msg: '代金券列表读取失败'}} : denied));
  assert.equal(programFailure.programAccess, true);
  assert.equal(programFailure.programReady, false);
  assert.match(programFailure.programLoadError, /代金券列表读取失败/);

  let attempts = 0;
  const retry = await mount(({url}) => {
    if (url.endsWith('programs')) return Promise.resolve(denied);
    attempts++;
    return Promise.resolve(attempts === 1 ? {data: {status: 500, msg: '请重试'}} : ok(orphanPage));
  });
  assert.equal(retry.orphanReady, false);
  await retry.refreshOrphans();
  assert.equal(retry.orphanReady, true);
  assert.equal(retry.orphanLoadError, '', 'a successful retry clears the load failure');

  let finishPost;
  let posts = 0;
  let reviewLoads = 0;
  const action = await mount(({method, url}) => {
    if (url.endsWith('programs')) return Promise.resolve(denied);
    if (method === 'post') {
      posts++;
      return new Promise(resolve => { finishPost = resolve; });
    }
    reviewLoads++;
    return Promise.resolve(reviewLoads === 1 ? ok(orphanPage) : {data: {status: 500, msg: '刷新失败'}});
  });
  const row = action.orphans[0];
  row.note = 'Checked native payment records';
  action.confirmReview(row, 'used');
  assert.equal(posts,0);
  const first = action.submitReview();
  const duplicate = action.resolve(row, 'used');
  assert.equal(posts, 1, 'a second click must not submit twice');
  finishPost(ok({status: 'used', review_id: 7}));
  await Promise.all([first, duplicate]);
  assert.match(action.notice, /已核销/, 'a saved decision stays visible if follow-up refresh fails');
  assert.match(action.orphanLoadError, /刷新失败/);
  assert.equal(action.orphanReady, false);

  for (const list of ['programs', 'pending-orphans']) {
    let failSecond = true;
    let total = 21;
    const pages = [];
    const view = await mount(({url, params}) => {
      if (url.endsWith('programs') !== (list === 'programs')) return Promise.resolve(denied);
      pages.push(params.page);
      if (params.page === 2 && failSecond) return Promise.resolve({data: {status: 500, msg: '读取失败'}});
      return Promise.resolve(ok({list: params.page === 1 ? [{id: 1}] : total > 20 ? [{id: 2}] : [], total}));
    });
    await (list === 'programs' ? view.turn(1) : view.turnOrphans(1));
    assert.equal(list === 'programs' ? view.page : view.orphanPage, 1, 'failed page must stay on the last displayed page');
    failSecond = false;
    await (list === 'programs' ? view.turn(1) : view.turnOrphans(1));
    assert.equal(pages.at(-1), 2, 'retry must request the same second page');
    total = 20;
    await (list === 'programs' ? view.refresh() : view.refreshOrphans());
    assert.equal(list === 'programs' ? view.page : view.orphanPage, 1, 'empty last page returns to a valid page');
    assert.equal(pages.at(-1), 1);
  }
  let settleFirst;
  const stale = await mount(({url, params}) => {
    if (!url.endsWith('programs')) return Promise.resolve(denied);
    if (params.keywords === 'old') return new Promise(resolve => { settleFirst = resolve; });
    return Promise.resolve(ok({list: [{id: 2}], total: 1}));
  });
  stale.keyword = 'old';
  const old = stale.search();
  stale.keyword = 'new';
  await stale.search();
  settleFirst(ok({list: [{id: 1}], total: 1}));
  await old;
  assert.equal(stale.programs[0].id, 2, 'late search must not overwrite newer results');
  let payload,finish;
  const lookup=await mount(({url,params,data})=>{
    if(url.endsWith('programs'))return Promise.resolve(ok(programPage));
    if(url.endsWith('/issue')){payload=data;return Promise.resolve(ok({id:99}));}
    if(url==='/client'&&params.keywords==='old')return new Promise(r=>{finish=r;});
    if(url==='/client')return Promise.resolve(ok({list:[{id:21,username:'测试客户'}]}));
    if(url==='/product')return Promise.resolve(ok({list:[{id:54,name:'同名商品'},{id:53,name:'同名商品',hidden:1}]}));
    return Promise.resolve(denied);
  });
  lookup.lookups.product.text='同名';await lookup.lookup('product');
  assert.match(lookup.lookups.product.rows[1].label,/53.*隐藏/);
  lookup.pick('product','54');lookup.pick('product','54');
  assert.equal(lookup.chosen.length,1);
  lookup.openGrant(programPage.list[0]);lookup.lookups.client.text='old';
  const pending=lookup.lookup('client');lookup.lookups.client.text='new';await lookup.lookup('client');
  finish(ok({list:[{id:7,username:'旧结果'}]}));await pending;
  lookup.pick('client','21');lookup.reviewGrant();
  assert.match(lookup.grantReview.label,/测试客户 #21/);assert.equal(payload,undefined);
  lookup.resetLookup('client');await lookup.issue();assert.equal(payload,undefined);
  await lookup.lookup('client');lookup.pick('client','21');lookup.reviewGrant();await lookup.issue();
  assert.equal(payload.client_id,'21');
  console.log('Voucher admin permission and review shell: PASS');
})().catch(error => { console.error(error); process.exitCode = 1; });
