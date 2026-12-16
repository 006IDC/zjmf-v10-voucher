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
      el: '#content', components: {comConfig, comPagination},
      data: {
        tab:'programs', creating:false, issuing:false, review:null,
        columns:[['id','ID',80],['title','名称'],['amount','面额',105],['state','状态',108],['range','有效期',310],['products','可用商品'],['op','操作',95]].map(([colKey,title,width])=>({colKey,title,width})),
        reviewColumns:[['order_id','订单 ID'],['client_id','客户 ID'],['grant_id','领用编号'],['discount','抵扣金额'],['note','核对依据',265],['op','操作',265]].map(([colKey,title,width])=>({colKey,title,width})),
        program: {title: '', amount: '', start: '', end: '', products: ''},
        lookups: {product: {text:'',rows:[],seq:0,loading:false,hint:''},client:{text:'',rows:[],seq:0,loading:false,hint:''}},
        chosen: [], recipient:'', grantReview:null,
        grant: {program: '', client: ''}, programs: [], page: 1, limit: 20, total: 0,
        keyword: '', status: 'all', busy: false, error: '', notice: '', programSequence: 0, orphanSequence: 0,
        programAccess: true, programReady: false, programLoadError: '',
        orphans: [], orphanPage: 1, orphanTotal: 0, orphanAccess: true, orphanReady: false, orphanLoadError: ''
      },
      async created() {
        await Promise.all([this.refresh(), this.refreshOrphans()]);
      },
      methods: {
        openCreate(){this.error='';this.creating=true;},
        openGrant(row) {
          if(this.busy || row?.state==='expired')return;
          this.error=''; this.resetLookup('client');this.lookups.client.text='';
          this.grant.program=row?String(row.id):'';
          this.issuing=true;
        },
        resetLookup(kind) {
          const q=this.lookups[kind];
          q.seq++; q.rows=[]; q.loading=false; q.hint='';
          if(kind==='client'){this.grant.client='';this.recipient='';this.grantReview=null;}
        },
        async lookup(kind) {
          const q=this.lookups[kind], text=q.text.trim();
          this.resetLookup(kind);
          if(!text){q.hint='请输入名称或编号再查询';return;}
          const seq=q.seq; q.loading=true;
          try {
            const {data}=await Axios({method:'get',url:'/'+kind,params:{keywords:text,page:1,limit:30}});
            if(seq!==q.seq)return;
            if(Number(data.status)!==200 || !Array.isArray(data.data?.list))throw Error('查询失败');
            q.rows=data.data.list.map(r=>({
              id:String(r.id),label:kind==='client'?(r.username||'未命名客户')+' #'+r.id:
                [r.product_group_name_first,r.product_group_name_second,r.name].filter(Boolean).join(' / ')+' #'+r.id+(Number(r.hidden)?'（隐藏）':'')
            }));
            q.hint=!q.rows.length?'未找到匹配项':Number(data.data.count)>q.rows.length?'仅显示前 30 项，请缩小范围':'';
          }catch(e){if(seq===q.seq)q.hint='无法读取列表，请检查权限，或使用编号。';}
          finally{if(seq===q.seq)q.loading=false;}
        },
        pick(kind,id) {
          const row=this.lookups[kind].rows.find(r=>r.id===id);
          if(kind==='client'){
            this.recipient=row?.label||'';this.grant.client=row?.id||'';
          }else if(row&&!this.chosen.some(p=>p.id===id))this.chosen.push(row);
        },
        reviewGrant(){
          if(this.busy || !this.issuing)return;
          const program=this.programs.find(p=>String(p.id)===this.grant.program);
          if(!program || program.state==='expired' || !/^[1-9]\d*$/.test(this.grant.client)){
            this.error='请选择有效代金券和领用客户。';return;
          }
          this.error='';
          this.grantReview={...this.grant,title:program.title,amount:program.amount,label:this.recipient||'客户 #'+this.grant.client};
        },
        confirmReview(row,decision){
          if(this.busy||!this.orphanReady)return;
          if(!row.note.trim()){this.error='请填写核对依据';return;}
          this.review={row,decision};
        },
        submitReview(){
          const item=this.review;this.review=null;
          if(item&&this.orphanReady&&this.orphans.includes(item.row))return this.resolve(item.row,item.decision);
        },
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
            if (denied(error)) {this.programAccess = false;this.tab='orphans';}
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
            if (denied(error)) {this.orphanAccess = false;this.tab='programs';}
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
            input.title=input.title.trim();input.products=input.products.trim();
            if(!input.title||!/^\d+(?:[.]\d{1,2})?$/.test(input.amount)||Number(input.amount)<=0)throw new Error('请填写名称和有效面额，面额最多两位小数。');
            const stamp=value=>new Date(String(value).replace(' ','T')).getTime()/1000;
            const start=stamp(input.start),end=stamp(input.end);
            if(!Number.isFinite(start)||!Number.isFinite(end)||end<=start)throw new Error('请核对有效期，结束时间须晚于开始时间。');
            const result = await request('post', 'programs', {
              title: input.title, amount: input.amount,
              start_at:start, end_at:end,
              product_ids: [...new Set([...this.chosen.map(p=>p.id), ...(input.products?input.products.split(/[,，]/).map(s=>s.trim()):[])])]
            });
            this.page = 1;
            this.grant.program = String(result.id);this.creating=false;this.chosen=[];this.resetLookup('product');this.lookups.product.text='';this.program={title:'',amount:'',start:'',end:'',products:''};
            this.notice = '已创建代金券。';
            await this.refresh();
          } catch (error) { this.error = notify(error); }
          finally { this.busy = false; }
        },
        async issue() {
          const review=this.grantReview;
          if(this.busy || !review || !this.issuing || review.client!==this.grant.client || review.program!==this.grant.program)return;
          this.grantReview=null;
          this.busy = true;
          this.error = this.notice = '';
          try {
            if(![this.grant.program,this.grant.client].every(v=>/^[1-9]\d*$/.test(v)))throw new Error('请填写有效的代金券 ID 和客户 ID。');
            const result = await request('post', 'programs/' + this.grant.program + '/issue', {client_id: this.grant.client});
            this.issuing=false;this.notice = '已发放，领用编号 #' + result.id;
          } catch (error) { this.error = notify(error); }
          finally { this.busy = false; }
        }
      }
    });
  }

  if (document.readyState === 'complete') mount();
  else window.addEventListener('load', mount, {once: true});
})();
