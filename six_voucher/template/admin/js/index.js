(() => {
  'use strict';

  async function request(method, path, data) {
    const response = await Axios({method, url: '/six_voucher_basic/' + path,
      ...(method === 'get' ? {params: data} : {data})});
    const result = response.data;
    if (Number(result.status) !== 200) {
      const error = new Error(result.msg || '操作失败');
      error.status = Number(result.status);
      throw error;
    }
    return result.data;
  }

  const notify = error => error.response?.data?.msg || error.message;
  const denied = error => [403, 404].includes(Number(error.status || error.response?.data?.status || error.response?.status));
  function mount() {
    if (!document.querySelector('#voucher-admin')) return;
    new Vue({
      el: '#voucher-admin',
      data: {
        program: {title: '', amount: '', start: '', end: '', products: ''},
        grant: {program: '', client: ''}, programs: [], page: 1, limit: 20, total: 0,
        keyword: '', status: 'all', busy: false, error: '', notice: '', programSequence: 0, orphanSequence: 0,
        programAccess: true, programReady: false, programLoadError: '',
        orphans: [], orphanPage: 1, orphanTotal: 0, orphanAccess: true, orphanReady: false, orphanLoadError: ''
      },
      async created() {
        await Promise.all([this.refresh(), this.refreshOrphans()]);
      },
      methods: {
        async refresh(page = this.page) {
          const sequence = ++this.programSequence;
          this.programReady = false;
          try {
            const result = await request('get', 'programs', {page, limit: this.limit, keywords: this.keyword, status: this.status});
            if (sequence !== this.programSequence) return false;
            const last = Math.max(1, Math.ceil(result.total / this.limit));
            if (page > last) return this.refresh(last);
            this.page = page;
            this.programs = result.list;
            this.total = result.total;
            this.programReady = true;
            this.programLoadError = '';
            return true;
          } catch (error) {
            if (sequence !== this.programSequence) return false;
            if (denied(error)) this.programAccess = false;
            else this.programLoadError = notify(error);
            return false;
          }
        },
        async refreshOrphans(page = this.orphanPage) {
          const sequence = ++this.orphanSequence;
          this.orphanReady = false;
          try {
            const result = await request('get', 'pending-orphans', {page, limit: this.limit});
            if (sequence !== this.orphanSequence) return false;
            const last = Math.max(1, Math.ceil(result.total / this.limit));
            if (page > last) return this.refreshOrphans(last);
            this.orphanPage = page;
            this.orphans = result.list.map(row => ({...row, note: ''}));
            this.orphanTotal = result.total;
            this.orphanReady = true;
            this.orphanLoadError = '';
            return true;
          } catch (error) {
            if (sequence !== this.orphanSequence) return false;
            if (denied(error)) this.orphanAccess = false;
            else this.orphanLoadError = notify(error);
            return false;
          }
        },
        async turnOrphans(delta) {
          const next = this.orphanPage + delta;
          if (next < 1 || next > Math.ceil(this.orphanTotal / this.limit)) return;
          await this.refreshOrphans(next);
        },
        async resolve(row, decision) {
          if (this.busy) return;
          if (!row.note) { this.error = '请填写核对依据'; return; }
          const label = decision === 'used' ? '确认已核销' : '确认未付款并退回';
          if (!window.confirm('订单 #' + row.order_id + '：' + label + '？此操作不可撤销。')) return;
          this.busy = true;
          this.error = this.notice = '';
          try {
            await request('post', 'pending-orphans/' + row.id + '/resolve', {decision, note: row.note});
            this.notice = '订单 #' + row.order_id + ' 已' + (decision === 'used' ? '核销' : '退回代金券') + '，核对记录已保存。';
            await this.refreshOrphans();
          } catch (error) { this.error = notify(error); }
          finally { this.busy = false; }
        },
        async search() { this.page = 1; await this.refresh(); },
        async turn(delta) {
          const next = this.page + delta;
          if (next < 1 || next > Math.ceil(this.total / this.limit)) return;
          await this.refresh(next);
        },
        range(row) {
          return [row.start_at, row.end_at].map(time => new Date(Number(time) * 1000).toLocaleString()).join(' 至 ');
        },
        state(row) { return {active: '进行中', upcoming: '未开始', expired: '已过期'}[row.state] || '待核对'; },
        async create() {
          if (this.busy) return;
          this.busy = true;
          this.error = this.notice = '';
          try {
            const input = this.program;
            const result = await request('post', 'programs', {
              title: input.title, amount: input.amount,
              start_at: new Date(input.start).getTime() / 1000, end_at: new Date(input.end).getTime() / 1000,
              product_ids: input.products ? input.products.split(/[,，]/).map(item => item.trim()) : []
            });
            this.page = 1;
            this.grant.program = result.id;
            this.notice = '已创建代金券。';
            await this.refresh();
          } catch (error) { this.error = notify(error); }
          finally { this.busy = false; }
        },
        async issue() {
          if (this.busy) return;
          this.busy = true;
          this.error = this.notice = '';
          try {
            const result = await request('post', 'programs/' + this.grant.program + '/issue', {client_id: this.grant.client});
            this.notice = '已发放，领用编号 #' + result.id;
          } catch (error) { this.error = notify(error); }
          finally { this.busy = false; }
        }
      }
    });
  }

  if (document.readyState === 'complete') mount();
  else window.addEventListener('load', mount, {once: true});
})();
