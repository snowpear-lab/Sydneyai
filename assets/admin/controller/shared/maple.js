!function () {
    'use strict';

    const groups = [
        ['虚拟卡', ['wallet', 'cardProducts', 'ledger', 'open', 'batchOpen', 'recharge', 'transactions']],
        ['直充与续费', ['config', 'accountCheck', 'quote', 'upgrade', 'task', 'cancel', 'subscriptionCancel', 'subscriptionRenew', 'invoice']],
        ['自助 CDK', ['catalog', 'configure', 'cdks', 'createCdks', 'voidCdk']]
    ];
    const actions = {
        wallet: ['查询钱包余额', '这里显示虚拟卡专用钱包的 USDT 余额和费率。批发商品使用单独的账户余额。', []],
        cardProducts: ['查询可用卡段', '开卡前请核对卡段编号、最低金额和商户限制。', []],
        ledger: ['查询钱包流水', '筛选条件可以留空。日期按本机时区填写，每页最多 50 条。', ['page', 'pageSize', 'kind', 'orderId', 'startAt', 'endAt']],
        open: ['开一张虚拟卡', '钱包将支付首充金额及每张 0.50 USDT 开卡费。请先在 MaplePass 配置服务器 IP 白名单。', ['productCode', 'initialAmount', 'idempotencyKey']],
        batchOpen: ['批量开卡', '每次最多 20 张。每张都将收取首充金额及 0.50 USDT 开卡费。', ['productCode', 'initialAmount', 'quantity', 'idempotencyKey']],
        recharge: ['给虚拟卡充值', '从卡台钱包扣款，金额须达到卡段的最低充值要求。', ['cardId', 'amountUsd', 'idempotencyKey']],
        transactions: ['查询交易记录', '查询授权流水及 3DS 验证记录。请勿向他人透露验证码。', ['cardId']],
        config: ['查看直充套餐与地区', '查询套餐编号、结算国家、升级路径和预估价格。', []],
        accountCheck: ['检测账号', '免费检测已授权账号的邮箱、套餐和地区。会话仅用于本次请求，提交后清空。', ['authSessionJson']],
        quote: ['查询实时价格', '免费查询指定套餐的结账金额和币种。仅填写已获授权的账号会话。', ['targetPlan', 'authSessionJson']],
        upgrade: ['提交直充任务', '将支付订阅费及 0.10 USDT 通道费。自动开卡和自动充值会另外动用卡台钱包，按需开启。', ['planId', 'checkoutCountry', 'clientOrderId', 'paymentMode', 'cancelAutoRenew', 'authSessionJson']],
        task: ['查询任务进度', '填写检测、报价、直充或续费请求返回的任务编号。进行中的任务会自动刷新，可随时暂停。', ['taskId']],
        cancel: ['取消排队任务', '只能取消还在排队的任务。请在任务进度中核对取消和通道费退款结果。', ['taskId']],
        subscriptionCancel: ['关闭自动续费', '关闭已授权账号的订阅自动续费。提交后请查看任务结果。', ['authSessionJson']],
        subscriptionRenew: ['绑定卡并开启续费', '为已授权的 Web 订阅绑定付款卡。续费时将自动扣款。', ['paymentMode', 'authSessionJson']],
        invoice: ['获取官方账单', '仅已成功的直充任务可查询账单链接。', ['taskId']],
        catalog: ['查看自动发码套餐', '买家付款后按订单生成 CDK 和兑换链接。要直接上架，请从「MaplePass 卡台」选择套餐和地区。', []],
        configure: ['配置自动发码套餐', '按套餐编号和国家新增或更新。单张成本须包含订阅费及制码费。启用后还需在「接入货源」入库和定价，已有商品请同步。', ['planId', 'checkoutCountry', 'title', 'unit_price_usdt', 'max_quantity', 'in_stock']],
        cdks: ['查询卡密列表', '查看已生成的 CDK、使用状态和兑换账号。卡密可直接兑换，请妥善保管。', []],
        createCdks: ['手动生成 CDK', '每张收取 0.10 USDT 制码费。用户在 cdk.bsxai.shop 兑换时，上游还会从可用虚拟卡扣取订阅费。每次最多 1000 张。', ['planId', 'checkoutCountry', 'quantity']],
        voidCdk: ['作废未使用的 CDK', '作废后无法兑换，制码费将退回卡台钱包。已发货的卡密请先核对订单。', ['code']]
    };
    const confirmed = new Set(['accountCheck', 'quote', 'upgrade', 'cancel', 'subscriptionCancel', 'subscriptionRenew',
        'open', 'batchOpen', 'recharge', 'createCdks', 'voidCdk', 'configure']);
    const jobs = new Set(['accountCheck', 'quote', 'upgrade', 'subscriptionCancel', 'subscriptionRenew', 'task']);
    const states = {
        queued: '排队中', running: '处理中', pending_verify: '等待验证', succeeded: '已完成', failed: '失败',
        cancelled: '已取消', RESERVED: '已预留', REFUNDED: '已退款', CHARGED: '已扣费',
        UNUSED: '未使用', USED: '已使用', VOIDED: '已作废'
    };
    const labels = {
        id: '编号', taskId: '任务编号', jobId: '任务编号', orderId: '订单编号', productCode: '卡段编号',
        clientOrderId: '商户订单号', idempotencyKey: '请求编号', planId: '套餐编号', checkoutCountry: '结算国家代码',
        cardId: '虚拟卡 ID', paymentMode: '付款方式', targetPlan: '目标套餐', cancelAutoRenew: '直充后关闭自动续费',
        autoOpenCard: '允许自动开卡', autoRechargeCard: '允许自动充值', authSessionJson: '已授权账号的会话 JSON',
        number: '银行卡号', cvc: '安全码', expMonth: '有效月', expYear: '有效年',
        title: '商品名称', quantity: '数量', unit_price_usdt: '单张完整成本（USDT）', max_quantity: '单次限购量（0 不限购）',
        unit_price_local: '单张完整成本', local_currency: '成本币种',
        in_stock: '启用该套餐', code: '兑换码', initialAmount: '每张首充金额（USD）', amountUsd: '充值金额（USD）',
        page: '页码', pageSize: '每页条数', kind: '流水类型', startAt: '开始时间', endAt: '结束时间',
        status: '状态', feeStatus: '通道费状态', serviceFeeStatus: '服务费状态', email: '邮箱', amount: '金额',
        walletBalanceUsdt: '钱包余额（USDT）', balanceUsdt: '余额（USDT）', availableUsdt: '可用余额（USDT）',
        currency: '币种', balance: '余额', available: '可用余额', card: '虚拟卡', createdAt: '创建时间',
        invoiceUrl: '账单链接', invoice_url: '账单链接', url: '链接', message: '说明', last4: '卡号后四位',
        name: '名称', product: '商品编号', bin: '卡段', brand: '品牌', price: '价格', usedAt: '兑换时间',
        redeemedEmail: '兑换账号', redeemedBy: '兑换账号', accountEmail: '账号邮箱', cardLast4: '卡号后四位'
    };

    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text != null) node.textContent = text;
        if (className) node.className = className;
        return node;
    }

    function button(text, onClick) {
        const node = element('button', i18n(text));
        node.type = 'button';
        node.addEventListener('click', onClick);
        return node;
    }

    function requestId() {
        return Array.from(crypto.getRandomValues(new Uint8Array(16)), b => b.toString(16).padStart(2, '0')).join('');
    }

    function field(name, action, defaults) {
        const optional = ['kind', 'orderId', 'startAt', 'endAt'].includes(name);
        const label = element('label', null, 'mp-' + name);
        const caption = element('span', i18n(labels[name]) + (optional ? i18n('（选填）') : ''));
        let control;
        if (['targetPlan', 'paymentMode'].includes(name)) {
            control = element('select');
            const items = name === 'targetPlan'
                ? [['plus', 'Plus'], ['pro5x', 'Pro 5x'], ['pro20x', 'Pro 20x'], ['promax', 'Pro Max']]
                : [['virtual', 'MaplePass 虚拟卡'], ['card', '自有银行卡']];
            if (name === 'paymentMode' && action === 'upgrade') items.push(['original_card', '原卡续费']);
            for (const [key, title] of items) control.add(new Option(i18n(title), key));
        } else {
            control = element('input');
            control.type = 'text';
            control.autocomplete = 'off';
            control.spellcheck = false;
            control.autocapitalize = 'none';
            control.required = !optional;
            control.maxLength = 128;
            if (['cancelAutoRenew', 'autoOpenCard', 'autoRechargeCard', 'in_stock'].includes(name)) {
                control.type = 'checkbox';
                control.required = false;
                control.checked = defaults[name] ?? (name === 'cancelAutoRenew');
                label.classList.add('mp-check');
            } else if (['page', 'pageSize', 'quantity', 'max_quantity'].includes(name)) {
                control.type = 'number';
                control.min = name === 'max_quantity' ? 0 : 1;
                control.max = name === 'page' ? 2147483647 : name === 'pageSize' ? 50 : action === 'batchOpen' ? 20 : 1000;
                control.value = name === 'pageSize' ? 20 : control.min;
            } else if (['initialAmount', 'amountUsd', 'unit_price_usdt'].includes(name)) {
                control.type = 'number';
                control.inputMode = 'decimal';
                control.step = name === 'unit_price_usdt' ? '0.000001' : '0.01';
                control.min = name === 'unit_price_usdt' ? '0.100001' : '0.01';
            } else if (name === 'authSessionJson') {
                control.type = 'password';
                control.maxLength = 131072;
                control.placeholder = i18n('仅粘贴本人或经授权的会话数据');
                control.dataset.private = 'true';
            } else if (['number', 'cvc', 'expMonth', 'expYear'].includes(name)) {
                control.inputMode = 'numeric';
                control.dataset.private = 'true';
                control.type = ['number', 'cvc'].includes(name) ? 'password' : 'text';
                control.maxLength = {number: 19, cvc: 4, expMonth: 2, expYear: 4}[name];
                control.pattern = {number: '[0-9]{12,19}', cvc: '[0-9]{3,4}', expMonth: '0[1-9]|1[0-2]', expYear: '20[0-9]{2}'}[name];
                control.placeholder = {number: '', cvc: '', expMonth: 'MM', expYear: 'YYYY'}[name];
            } else if (['startAt', 'endAt'].includes(name)) {
                control.type = 'datetime-local';
            } else if (['clientOrderId', 'idempotencyKey'].includes(name)) {
                control.value = 'syd_' + requestId();
            } else if (name === 'checkoutCountry') {
                control.maxLength = 2;
                control.pattern = '[A-Za-z]{2}';
                control.placeholder = 'PH';
            } else if (name === 'planId') {
                control.placeholder = 'plus-monthly';
            } else if (name === 'code') {
                control.placeholder = 'MPC-XXXX-XXXX-XXXX';
            }
        }
        control.name = name;
        if (control.type !== 'checkbox' && defaults[name] != null) control.value = defaults[name];
        if (['authSessionJson', 'title', 'clientOrderId', 'idempotencyKey', 'code'].includes(name)) label.classList.add('mp-wide');
        if (control.type === 'checkbox') label.append(control, caption);
        else label.append(caption, control);
        return label;
    }

    function readFields(fields) {
        const params = {};
        fields.querySelectorAll('input,select').forEach(input => {
            if (input.disabled) return;
            let value = input.type === 'checkbox' ? input.checked : input.value.trim();
            if (input.type === 'datetime-local' && value) value = new Date(value).toISOString();
            if (['number', 'cvc', 'expMonth', 'expYear'].includes(input.name)) {
                params.card = params.card || {};
                params.card[input.name] = value;
            } else {
                params[input.name] = value;
            }
        });
        return params;
    }

    function summary(action, params) {
        const parts = [i18n(actions[action][0])];
        for (const name of ['planId', 'targetPlan', 'checkoutCountry', 'taskId', 'cardId', 'productCode', 'code', 'quantity', 'title', 'unit_price_usdt', 'max_quantity', 'in_stock']) {
            if (params[name] == null || params[name] === '') continue;
            parts.push(i18n(labels[name]) + ' ' + (typeof params[name] === 'boolean' ? i18n(params[name] ? '是' : '否') : params[name]));
        }
        if (params.initialAmount) {
            const n = Number(params.quantity || 1);
            parts.push(i18n('合计首充') + ' ' + (Number(params.initialAmount) * n).toFixed(2) + ' USD');
            parts.push(i18n('开卡费') + ' ' + (0.50 * n).toFixed(2) + ' USDT');
        }
        if (params.amountUsd) parts.push(Number(params.amountUsd).toFixed(2) + ' USD');
        if (action === 'createCdks') parts.push(i18n('制码费') + ' ' + (Number(params.quantity) * 0.10).toFixed(2) + ' USDT');
        if (params.paymentMode === 'card') parts.push(i18n('银行卡尾号') + ' ' + params.card.number.slice(-4));
        if (params.paymentMode === 'original_card') parts.push(i18n('原卡续费'));
        if (action === 'upgrade') parts.push(i18n(params.cancelAutoRenew ? '直充后关闭自动续费' : '保留自动续费'));
        if (params.autoOpenCard) parts.push(i18n('允许自动开卡'));
        if (params.autoRechargeCard) parts.push(i18n('允许自动充值'));
        if (params.authSessionJson) parts.push(i18n('我已获得账号授权，同意将所填资料发送至 MaplePass。'));
        return parts.join(' · ');
    }

    function renderResult(host, action, data, selectAction) {
        host.replaceChildren();
        host.hidden = false;
        const value = data?.data ?? data;
        const record = value?.job ?? value?.task ?? value?.wallet ?? value;
        const entries = Array.isArray(value) ? value :
            ['cdks', 'codes', 'cards', 'items', 'transactions', 'entries', 'products', 'plans', 'records', 'list'].map(key => value?.[key]).find(Array.isArray);
        function describe(object) {
            const row = element('div', null, 'mp-entry');
            if (action === 'createCdks' && typeof object === 'string' && /^MPC-[A-Za-z0-9-]+$/.test(object)) {
                row.append(element('strong', object), element('bdi', 'https://cdk.bsxai.shop/?code=' + encodeURIComponent(object)));
                return row;
            }
            if (typeof object !== 'object' || !object) {
                row.append(element('bdi', String(object ?? '—')));
                return row;
            }
            const list = element('dl');
            for (const [key, raw] of Object.entries(object)) {
                if (raw == null || typeof raw === 'object' || raw === '') continue;
                const label = Object.hasOwn(labels, key) ? i18n(labels[key]) : key;
                const text = typeof raw === 'boolean' ? i18n(raw ? '是' : '否') :
                    (Object.hasOwn(states, raw) ? i18n(states[raw]) + ' (' + raw + ')' : String(raw));
                list.append(element('dt', label), element('dd', text));
            }
            if (list.childElementCount) row.append(list);
            if (action === 'catalog' && object.unit_price_local != null) {
                row.append(element('p', i18n('卡台直接上架的商品，请在「商品管理」调整售价或下架。')));
            } else if (action === 'catalog' && object.planId) {
                row.append(button('编辑套餐', () => selectAction('configure', object)));
            }
            if (action === 'cardProducts' && (object.productCode || object.code)) {
                row.append(button('使用此卡段开卡', () => selectAction('open', {productCode: object.productCode || object.code})));
            }
            if (action === 'cdks' && object.status === 'UNUSED' && object.code) {
                row.append(button('核对并作废', () => selectAction('voidCdk', {code: object.code})));
            }
            if (!row.childElementCount) row.append(element('pre', JSON.stringify(object, null, 2)));
            return row;
        }
        if (entries) {
            if (!entries.length) {
                host.append(element('p', i18n(action === 'catalog' ? '还没有自动发码套餐。' : '暂无记录。')));
            } else {
                const records = element('div', null, 'mp-result-list');
                let position = 0;
                const more = button('显示更多记录', append);
                function append() {
                    for (const item of entries.slice(position, position + 25)) records.append(describe(item));
                    position += 25;
                    more.hidden = position >= entries.length;
                }
                host.append(records, more);
                append();
            }
        } else if (record && Object.keys(record).length) {
            host.append(describe(record));
        }
        if (action === 'catalog') host.append(button('新增自动发码套餐', () => selectAction('configure')));
        if (action === 'configure') host.append(element('p', i18n('套餐已保存。回到店铺选择「接入货源」入库，已有商品请选择「同步商品」。')));
        if (action === 'ledger') {
            const pager = element('div', null, 'mp-bar');
            const fields = host.closest('dialog').querySelector('.mp-fields');
            // 保留本地日期控件的原始值。只有发往服务器时才转成 UTC。
            const params = Object.fromEntries(Array.from(fields.querySelectorAll('input'), input => [input.name, input.value]));
            const current = Number(params.page);
            if (current > 1) pager.append(button('上一页', () => selectAction('ledger', {...params, page: current - 1}, true)));
            if (entries?.length >= Number(params.pageSize)) pager.append(button('下一页', () => selectAction('ledger', {...params, page: current + 1}, true)));
            if (pager.childElementCount) host.append(pager);
        }
        if (action !== 'catalog' && action !== 'configure') {
            const details = element('details');
            details.append(element('summary', i18n('查看完整脱敏结果')), element('pre', JSON.stringify(data, null, 2)));
            host.append(details);
        }
    }

    let active;
    function open(storeId, initialAction = 'wallet') {
        active?.close();
        const panel = document.getElementById('maple-panel-template').content.firstElementChild.cloneNode(true);
        const find = selector => panel.querySelector(selector);
        const form = find('form');
        const groupBar = find('.mp-groups');
        const operation = find('[name="operation"]');
        const fields = find('.mp-fields');
        const submit = find('.mp-actions .mp-submit');
        const reset = find('.mp-reset');
        const confirmation = find('.mp-confirm');
        const accept = find('.mp-accept');
        const back = find('.mp-back');
        const status = find('[role="status"]');
        const error = find('[role="alert"]');
        const results = find('.mp-results');
        const pollBar = element('div', null, 'mp-bar');
        results.before(pollBar);
        const opener = document.activeElement;
        let action, requestNumber, busy = false, completed = false, stopped = false;
        let timer, generation = 0, readController;

        function stopPolling() {
            generation++;
            clearTimeout(timer);
            readController?.abort();
            readController = null;
            pollBar.replaceChildren();
        }
        function clearPrivate() {
            fields.querySelectorAll('[data-private]').forEach(input => { input.value = ''; });
        }
        function close() {
            if (stopped) return;
            stopped = true;
            stopPolling();
            clearPrivate();
            results.replaceChildren();
            panel.close();
            panel.remove();
            if (active?.close === close) active = null;
            if (opener?.isConnected) opener.focus({preventScroll: true});
        }
        function lockInputs(locked) {
            fields.querySelectorAll('input,select').forEach(input => { input.disabled = locked; });
            groupBar.querySelectorAll('button').forEach(item => { item.disabled = busy; });
            operation.disabled = busy;
            submit.disabled = locked || completed;
            reset.disabled = busy;
        }
        function confirmView(open) {
            confirmation.hidden = !open;
            find('.mp-actions').hidden = open;
            lockInputs(open || busy);
            if (open) back.focus();
        }
        function selectAction(next, defaults = {}, run = false) {
            if (busy) return;
            stopPolling();
            clearPrivate();
            completed = false;
            action = next;
            const group = groups.findIndex(([, items]) => items.includes(action));
            Array.from(groupBar.children).forEach((node, i) => node.setAttribute('aria-pressed', String(i === group)));
            operation.replaceChildren(...groups[group][1].map(key => new Option(i18n(actions[key][0]), key)));
            operation.value = next;
            const [title, note, names] = actions[action];
            find('.mp-note').textContent = i18n(note);
            submit.textContent = i18n(title);
            accept.textContent = i18n('确认') + i18n(title);
            fields.replaceChildren(...names.map(name => field(name, action, defaults)));
            const mode = find('[name="paymentMode"]');
            if (mode) {
                const updatePayment = () => {
                    fields.querySelectorAll('[data-payment]').forEach(node => node.remove());
                    const names = mode.value === 'card' ? ['number', 'cvc', 'expMonth', 'expYear']
                        : mode.value === 'virtual' ? (action === 'upgrade' ? ['cardId', 'autoOpenCard', 'autoRechargeCard'] : ['cardId']) : [];
                    const nodes = names.map(name => field(name, action, {}));
                    nodes.forEach(node => { node.dataset.payment = 'true'; });
                    mode.parentElement.after(...nodes);
                    const auto = find('[name="autoOpenCard"]');
                    if (auto) auto.addEventListener('change', () => {
                        const card = find('[name="cardId"]');
                        card.required = !auto.checked;
                        card.placeholder = auto.checked ? i18n('自动开卡时可留空') : '';
                    });
                };
                mode.addEventListener('change', updatePayment);
                updatePayment();
            }
            requestNumber = action === 'createCdks' ? requestId() : null;
            error.textContent = status.textContent = '';
            results.hidden = reset.hidden = true;
            results.replaceChildren();
            confirmView(false);
            panel.scrollTop = 0;
            if (run) form.requestSubmit();
        }

        const jobKinds = new Map();

        async function request(name, values, signal) {
            if (name === 'task' && jobKinds.has(values.taskId)) values = {...values, kind: jobKinds.get(values.taskId)};
            const response = await fetch('/admin/api/store/maple', {
                method: 'POST', credentials: 'same-origin', mode: 'same-origin', cache: 'no-store',
                redirect: 'error', signal,
                headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'},
                body: new URLSearchParams({id: String(storeId), action: name, secret_payload: JSON.stringify(values)})
            });
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (result.code !== 200) {
                const failure = new Error();
                failure.hint = String(result.msg || i18n('操作失败，请核对填写内容和账户权限。'));
                throw failure;
            }
            return result.data;
        }

        function displayJob(data, previousId, attempt) {
            const value = data?.data ?? data;
            const job = value?.job ?? value?.task ?? value;
            const id = String(job?.id ?? job?.taskId ?? job?.jobId ?? previousId ?? '');
            // 检测和报价任务的查询地址与直充任务不同，按卡台返回的地址区分。
            const kind = /\/upgrades\/(account-check|quote|subscription-cancel|subscription-renew)\/[^/]+$/.exec(String(value?.pollPath ?? ''))?.[1];
            if (kind) jobKinds.set(id, kind);
            const state = String(job?.status || job?.state || '').toLowerCase();
            if (!/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/.test(id)) return;
            const label = i18n('任务编号') + ' ' + id;
            const current = generation;
            const resume = () => selectAction('task', {taskId: id}, true);
            const paused = () => {
                stopPolling();
                status.textContent = label + ' · ' + i18n('已暂停刷新，可重新查询进度。');
                pollBar.append(button('查询进度', resume));
            };
            pollBar.replaceChildren();
            status.textContent = label + (Object.hasOwn(states, state) ? ' · ' + i18n(states[state]) : '');
            if (['succeeded', 'failed', 'cancelled'].includes(state)) {
                if (state === 'succeeded' && ['upgrade', 'task'].includes(action)) {
                    pollBar.append(button('获取官方账单', () => selectAction('invoice', {taskId: id})));
                }
                if (state === 'failed') error.textContent = i18n('任务失败，请核对任务详情与钱包流水后再操作。');
                return;
            }
            if (attempt >= 30 || (state && !['queued', 'running', 'pending_verify', 'pending', 'processing'].includes(state))) {
                paused();
                return;
            }
            pollBar.append(button('暂停刷新', paused));
            if (state === 'queued' && ['upgrade', 'task'].includes(action)) {
                pollBar.append(button('取消排队任务', () => selectAction('cancel', {taskId: id})));
            }
            status.textContent += ' · ' + i18n('每 5 秒刷新');
            timer = setTimeout(async () => {
                readController = new AbortController();
                try {
                    const result = await request('task', {taskId: id}, readController.signal);
                    if (generation !== current) return;
                    renderResult(results, 'task', result, selectAction);
                    displayJob(result, id, attempt + 1);
                } catch (err) {
                    if (generation !== current) return;
                    paused();
                    error.textContent = err.hint || i18n('查询中断，请用任务编号重新查询。');
                }
            }, 5000);
        }

        async function send() {
            if (busy || completed || stopped) return;
            stopPolling();
            const params = readFields(fields);
            if (confirmed.has(action)) params.confirm = true;
            if (requestNumber) params.requestId = requestNumber;
            busy = true;
            confirmView(false);
            clearPrivate();
            error.textContent = '';
            status.textContent = i18n('正在提交，请勿重复操作…');
            results.hidden = true;
            try {
                const result = await request(action, params);
                if (stopped) return;
                status.textContent = i18n('已收到结果');
                completed = confirmed.has(action) && !['configure', 'accountCheck', 'quote'].includes(action);
                reset.hidden = !completed;
                renderResult(results, action, result, selectAction);
                if (jobs.has(action)) displayJob(result, params.taskId, 0);
            } catch (err) {
                if (stopped) return;
                status.textContent = '';
                error.textContent = err.hint || i18n('未收到结果，请检查网络及卡台记录。');
                if (confirmed.has(action) && !['configure', 'accountCheck', 'quote'].includes(action)) {
                    error.textContent += ' ' + i18n('先核对原记录，切勿重复扣款。');
                    reset.hidden = false;
                }
            } finally {
                busy = false;
                if (!stopped) {
                    lockInputs(false);
                    const feedback = find('.mp-feedback');
                    if (feedback.getBoundingClientRect().bottom > panel.getBoundingClientRect().bottom) {
                        feedback.scrollIntoView({block: 'start', behavior: 'instant'});
                    }
                }
            }
        }

        for (const [title, operations] of groups) {
            groupBar.append(button(title, () => selectAction(operations[0])));
        }
        operation.addEventListener('change', () => selectAction(operation.value));
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (busy || completed || !confirmation.hidden) return;
            if (!confirmed.has(action)) {
                send();
                return;
            }
            stopPolling();
            error.textContent = status.textContent = '';
            find('#mp-summary').textContent = summary(action, readFields(fields));
            confirmView(true);
        });
        back.addEventListener('click', () => { confirmView(false); submit.focus(); });
        accept.addEventListener('click', () => {
            if (confirmation.hidden || busy) return;
            lockInputs(false);
            if (form.reportValidity()) send();
            else confirmView(false);
        });
        reset.addEventListener('click', () => selectAction(action));
        function requestClose() {
            if (!busy || window.confirm(i18n('请求仍在处理中，关闭不会撤销操作。关闭后请先核对卡台记录。'))) close();
        }
        find('.mp-close').addEventListener('click', requestClose);
        panel.addEventListener('cancel', event => {
            event.preventDefault();
            if (!confirmation.hidden) back.click();
            else requestClose();
        });
        active = {close};
        document.body.append(panel);
        selectAction(initialAction);
        panel.showModal();
        operation.focus();
    }

    window.MaplePassPanel?.close();
    window.MaplePassPanel = {open, close: () => active?.close()};
}();
