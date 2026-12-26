!function () {
    'use strict';
    const host = document.getElementById('maple-desk');
    if (!host) return;
    const get = name => host.querySelector('[data-desk="' + name + '"]');
    const dialog = get('dialog'), form = get('form'), connect = get('connect');
    const field = name => form.elements.namedItem(name);
    const ctrl = new AbortController();
    const text = (name, value = '') => { get(name).textContent = value; };
    let account = 0, currency = '', categories = [], plans = [], selected, pending, upgradeWallet = false, upgradeState = null;
    let busy = false, publishing = false;

    async function request(action, payload = {}) {
        const response = await fetch('/admin/api/maple/desk', {
            method: 'POST', mode: 'same-origin', credentials: 'same-origin', cache: 'no-store',
            redirect: 'error', signal: ctrl.signal,
            headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'},
            body: new URLSearchParams({action, secret_payload: JSON.stringify(payload)})
        });
        if (!response.ok) throw new Error();
        const result = await response.json();
        if (result.code !== 200) {
            const err = new Error();
            err.hint = result.msg;
            throw err;
        }
        return result.data;
    }

    function setBusy(value) {
        busy = value;
        for (const name of ['refresh', 'change', 'save', 'key', 'cancel']) get(name).disabled = value;
        get('list').setAttribute('aria-busy', String(value));
    }

    function authorization(show) {
        get('key').value = '';
        connect.hidden = !show;
        get('account').hidden = !account || show;
        get('tools').hidden = !account;
        get('refresh').hidden = show;
        get('cancel').hidden = !account;
        get('list').hidden = show;
        get('extras').hidden = show || !plans.some(p => !p.direct);
        text('hint', account
            ? i18n('请使用同一个 MaplePass 账户的新密钥。更新会同时影响已有商品的发码和批发订单。')
            : i18n('首次连接只需填写一次密钥。请先在 MaplePass 放行服务器出口 IP，连接只会查询钱包。'));
        text('save', i18n(account ? '更新授权' : '连接卡台'));
    }

    function showPlans() {
        const list = get('list');
        list.replaceChildren();
        const direct = plans.filter(plan => plan.direct);
        const upgradePlans = plans.filter(plan => !plan.direct && plan.id === 'subscription-upgrade');
        const others = plans.filter(plan => !plan.direct && plan.id !== 'subscription-upgrade');
        get('extras').hidden = !upgradePlans.length && !others.length;
        text('other', others.map(plan => plan.name).join('、'));
        if (!direct.length) text('status', i18n('当前没有可自动发码的套餐，请查看下方会员升级业务。'));
        for (const plan of direct) {
            const row = document.createElement('article');
            row.className = 'desk-row';
            const details = document.createElement('div');
            const title = document.createElement('h3');
            title.textContent = plan.name;
            const summary = document.createElement('p');
            const existing = plan.regions.filter(r => r.product);
            const available = plan.regions.filter(r => !r.product && r.configured?.enabled !== false);
            summary.textContent = [
                i18n('可选地区') + ' ' + available.length,
                ...(existing.length ? [i18n('已入库') + ' ' + existing.length] : [])
            ].join(' · ');
            details.append(title, summary);
            if (existing.length) {
                const info = document.createElement('p');
                info.textContent = existing.map(region =>
                    region.name + ' #' + region.product.id + ' ' + region.product.price + ' ' + currency +
                    ' (' + i18n(region.product.listed ? '已上架' : '未上架或已隐藏') + ')'
                ).join('、');
                details.append(info);
            }
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = i18n('选择上架');
            button.setAttribute('aria-label', button.textContent + ' ' + plan.name);
            button.addEventListener('click', () => openOffer(plan, available));
            row.append(details);
            if (available.length && categories.length) {
                row.append(button);
            } else if (!existing.length) {
                summary.textContent = i18n(categories.length ? '暂无可用地区，请核对套餐状态后刷新。' : '请先启用一个可见的主站分类。');
            }
            list.append(row);
        }
        for (const plan of upgradePlans) {
            const row = document.createElement('article');
            row.className = 'desk-row';
            const details = document.createElement('div');
            const title = document.createElement('h3');
            title.textContent = plan.name + ' · 会员升级';
            const summary = document.createElement('p');
            summary.dataset.desk = 'upgradeSummary';
            summary.textContent = upgradeWallet ? accessText() : i18n('试算和保存升级草稿需要卡台钱包授权。');
            if (!upgradeWallet) {
                details.append(title, summary);
                row.append(details);
                list.append(row);
                continue;
            }
            details.append(title, summary);
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = i18n('试算与开放');
            button.setAttribute('aria-label', button.textContent + ' ' + plan.name);
            button.addEventListener('click', openCalculator);
            row.append(details, button);
            list.append(row);
        }
        if (!categories.length) {
            const categoryLink = document.createElement('a');
            categoryLink.href = '/admin/category/index';
            categoryLink.textContent = i18n('前往分类管理');
            list.prepend(categoryLink);
        }
    }

    async function load() {
        if (busy || publishing) return;
        setBusy(true);
        text('error');
        text('status', i18n('正在读取卡台授权…'));
        plans = [];
        get('list').replaceChildren();
        get('extras').hidden = true;
        try {
            const state = await request('status');
            account = state.account;
            currency = state.currency;
            authorization(!account);
            if (!account) {
                text('status', i18n('尚未连接 MaplePass 卡台'));
                return;
            }
            text('status', i18n('正在获取卡台套餐和结算地区…'));
            const data = await request('plans', {account});
            plans = data.plans;
            upgradeWallet = data.upgradeWallet === true;
            upgradeState = data.upgrade || null;
            currency = data.currency;
            categories = data.categories;
            text('status', i18n('已获取最新套餐。付款后按订单制码，上架不会扣款。'));
            showPlans();
        } catch (err) {
            text('status');
            text('error', err.hint || i18n('读取失败，请检查连接并刷新套餐。'));
        } finally {
            setBusy(false);
        }
    }

    connect.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        if (account && !window.confirm(i18n('确认使用新密钥替换现有授权？已有订单和卡台将使用新密钥。'))) return;
        const key = get('key').value.trim();
        get('key').value = '';
        setBusy(true);
        text('status', i18n('正在核对卡台授权…'));
        text('error');
        try {
            const data = await request('connect', {account, api_key: key, confirm: true});
            account = data.account;
            authorization(false);
        } catch (err) {
            text('status');
            text('error', err.hint || i18n('未确认连接结果，请重新打开卡台核对授权。'));
            return;
        } finally {
            setBusy(false);
        }
        await load();
    });

    function review(value) {
        get('actions').hidden = value;
        get('review').hidden = !value;
        for (const node of form.querySelectorAll('input,select')) node.disabled = value;
        get('estimate').disabled = value;
        if (value) get('back').focus();
        else pending = null;
    }

    function currentRegion() {
        return selected.regions.find(region => region.code === field('region').value);
    }

    function chooseRegion() {
        const region = currentRegion();
        const configured = region?.configured;
        text('problem');
        field('cost').value = configured?.cost ?? '';
        field('price').value = '';
        field('price').setCustomValidity('');
        field('maximum').value = configured?.maximum ?? 0;
        field('cost').readOnly = field('maximum').readOnly = !!configured;
        field('title').value = configured?.name || selected.name + (region ? ' · ' + region.name : '');
        get('quote').hidden = !region;
        get('estimate').hidden = !region?.estimate || !!configured;
        if (!region) return;
        const lines = [];
        if (region.quote) lines.push(i18n('当地参考价') + ' ' + region.quote);
        if (region.estimate && !configured) lines.push(i18n('含充值、通道、制码和开卡预留的参考成本') + ' ' + Number(region.estimate).toFixed(2) + ' ' + currency);
        lines.push(i18n(configured ? '沿用已有套餐的完整成本和限购量。' : '实际扣款以兑换时为准，请核对完整成本。'));
        text('reference', lines.join(' · '));
    }

    function openOffer(plan, regions) {
        if (busy || publishing) return;
        selected = plan;
        form.reset();
        text('progress');
        text('problem');
        text('costLabel', i18n('单张完整成本') + ' (' + currency + ')');
        text('priceLabel', i18n('单张售价') + ' (' + currency + ')');
        host.querySelector('#desk-product-title').textContent = plan.name;
        field('region').replaceChildren(new Option(i18n('请选择地区'), ''), ...regions.map(r => new Option(r.name + ' (' + r.code + ')', r.code)));
        field('category').replaceChildren(new Option(i18n('请选择分类'), ''), ...categories.map(c => new Option(c.name, c.id)));
        review(false);
        chooseRegion();
        dialog.showModal();
        field('region').focus();
    }

    const upgrade = get('upgrade'), principal = get('principal');
    const upgradeControls = ['calculate', 'draft', 'dismiss', 'saveAccess', 'saveReconcile'];

    function accessText() {
        if (!upgradeState) return i18n('暂未上架。可按补差金额试算售价或保存隐藏草稿。');
        const item = i18n('商品') + ' #' + upgradeState.id + ' · ';
        if (upgradeState.mode === 'open') return item + i18n('已对所有买家开放');
        if (upgradeState.mode === 'trial') return item + i18n('仅测试会员可购买') + ' #' + upgradeState.trial
            + ' · ' + i18n('购买页') + ' /item/' + upgradeState.id;
        return item + i18n('未开放');
    }

    function chooseMode() {
        const trial = get('mode').value === 'trial';
        get('trialField').hidden = !trial;
        get('trial').required = trial;
        get('trial').disabled = !trial;
    }

    function showAccess() {
        get('draftArea').hidden = !!upgradeState;
        get('access').hidden = get('reconcile').hidden = !upgradeState;
        text('upgradeSummary', accessText());
        if (!upgradeState) return;
        get('mode').value = upgradeState.mode;
        get('trial').value = upgradeState.trial ?? '';
        get('cardId').value = upgradeState.cardId;
        text('accessState', accessText() + (upgradeState.verified ? ''
            : ' · ' + i18n('还没有真实升级成功的订单，建议先用测试会员跑通一单')));
        chooseMode();
    }

    async function manageUpgrade(action, payload, done) {
        if (busy || publishing || !upgradeWallet) return;
        publishing = true;
        text('upgradeError');
        text('receipt', i18n('正在提交…'));
        for (const key of upgradeControls) get(key).disabled = true;
        try {
            text('receipt', done(await request(action, {account, confirm: true, ...payload})));
        } catch (err) {
            text('receipt');
            text('upgradeError', err.hint || i18n('未能确认操作结果，请刷新后核对。'));
        } finally {
            publishing = false;
            for (const key of upgradeControls) get(key).disabled = false;
            get(get('receipt').textContent ? 'receipt' : 'upgradeError').scrollIntoView({block: 'nearest', behavior: 'instant'});
        }
    }

    function openCalculator() {
        if (busy || publishing || !upgradeWallet) return;
        get('calculator').reset();
        get('reconcile').reset();
        showAccess();
        for (const key of ['totals', 'receipt', 'upgradeError']) text(key);
        upgrade.showModal();
        principal.focus();
    }

    function displayTotals(data) {
        const price = document.createElement('strong');
        price.textContent = i18n('参考售价') + ' ' + data.base + ' ' + data.currency;
        const cost = document.createElement('p');
        cost.textContent = i18n('总成本') + ' ' + data.cost + ' ' + data.currency
            + ' · ' + i18n('汇率') + ' ' + Number(data.factor);
        const fees = document.createElement('p');
        fees.textContent = i18n('通道费') + ' ' + data.serviceFee + ' USDT · '
            + i18n('开卡预留') + ' ' + data.openingFee + ' USDT · '
            + i18n('充值费率') + ' ' + Number((Number(data.rechargeRate) * 100).toFixed(4)) + '%';
        get('totals').replaceChildren(price, cost, fees);
    }

    async function upgradeAction(save) {
        if (busy || publishing || !upgradeWallet) return;
        if (!save && !get('calculator').reportValidity()) return;
        publishing = true;
        text('upgradeError');
        text(save ? 'receipt' : 'totals', i18n(save ? '正在保存草稿…' : '正在读取卡台费用…'));
        principal.readOnly = true;
        for (const key of upgradeControls) get(key).disabled = true;
        try {
            if (save) {
                const saved = await request('saveUpgradeDraft', {
                    account, currency, confirm: true, pricing: 'regional_10', autoRechargeCapUsd: '600.00'
                });
                text('receipt', i18n(saved.created ? '已保存草稿' : '已有草稿') + ' #' + saved.id + ' · ' + i18n('未上架'));
                upgradeState = {id: saved.id, mode: 'closed', trial: null, cardId: '', verified: false};
                showAccess();
            } else {
                displayTotals(await request('previewUpgrade', {account, principal: principal.value}));
            }
        } catch (err) {
            text(save ? 'receipt' : 'totals');
            text('upgradeError', err.hint || i18n('未能确认操作结果，请刷新后核对。'));
        } finally {
            principal.readOnly = publishing = false;
            for (const key of upgradeControls) get(key).disabled = false;
        }
    }

    get('calculator').addEventListener('submit', event => {
        event.preventDefault();
        upgradeAction(false);
    });
    principal.addEventListener('input', () => { text('totals'); text('upgradeError'); });
    get('draft').addEventListener('click', () => upgradeAction(true));
    get('mode').addEventListener('change', chooseMode);
    get('access').addEventListener('submit', event => {
        event.preventDefault();
        const mode = get('mode').value;
        const risk = upgradeState.verified ? '' : i18n('还没有真实升级成功的订单，买家可能付款后升级失败，需要你处理退款。') + '\n';
        if (mode === 'open' && !window.confirm(risk + i18n('确认对所有买家开放？买家的登录会话会经过本站并发给 MaplePass。'))) return;
        manageUpgrade('publishUpgrade', {
            mode, trial: mode === 'trial' ? Number(get('trial').value) : null, cardId: get('cardId').value.trim(),
            acceptRisk: mode === 'open'
        }, data => {
            upgradeState = data;
            showAccess();
            return i18n('已保存') + ' · ' + accessText();
        });
    });
    get('reconcile').addEventListener('submit', event => {
        event.preventDefault();
        manageUpgrade('reconcileUpgrade', {
            tradeNo: get('tradeNo').value.trim(), taskId: get('taskId').value.trim(), notSubmitted: get('notSubmitted').checked
        }, data => i18n('订单') + ' ' + data.tradeNo + ' · ' + data.status);
    });
    get('dismiss').addEventListener('click', () => { if (!publishing) upgrade.close(); });
    upgrade.addEventListener('cancel', event => { if (publishing) event.preventDefault(); });

    field('region').addEventListener('change', chooseRegion);
    for (const name of ['cost', 'price']) field(name).addEventListener('input', () => field('price').setCustomValidity(''));
    get('estimate').addEventListener('click', () => {
        const region = currentRegion();
        if (!region?.estimate || region.configured) return;
        field('cost').value = Number(region.estimate).toFixed(2);
        field('price').setCustomValidity('');
        field('price').focus();
    });

    form.addEventListener('submit', event => {
        event.preventDefault();
        const region = currentRegion();
        if (!region || publishing || pending || !form.reportValidity()) return;
        if (Number(field('price').value) < Number(field('cost').value)) {
            field('price').setCustomValidity(i18n('售价低于完整成本，请重新核对。'));
            field('price').reportValidity();
            return;
        }
        pending = {
            action: 'publish',
            account, currency, planId: selected.id, checkoutCountry: region.code,
            category: Number(field('category').value), maximum: Number(field('maximum').value),
            title: field('title').value.trim(), cost: field('cost').value, price: field('price').value, confirm: true
        };
        text('problem');
        text('summary', [
            i18n('商品') + ' ' + pending.title,
            i18n('发码套餐') + ' ' + selected.name + ' · ' + region.name + ' (' + region.code + ')',
            i18n('分类') + ' ' + field('category').selectedOptions[0].textContent,
            i18n('成本') + ' ' + pending.cost + ' ' + currency + ' · ' + i18n('售价') + ' ' + pending.price + ' ' + currency,
            pending.maximum === 0 ? i18n('不限购') : i18n('单次限购量') + ' ' + pending.maximum,
            i18n('确认后立即上架，游客与会员售价相同。')
        ].join('\n'));
        review(true);
    });

    get('publish').addEventListener('click', async () => {
        if (!pending || publishing) return;
        publishing = true;
        get('back').disabled = get('close').disabled = get('publish').disabled = true;
        text('progress', i18n('正在复核套餐并上架…'));
        try {
            const product = await request(pending.action, pending);
            currentRegion().product = product;
            dialog.close();
            showPlans();
            text('status', i18n('已上架') + ' #' + product.id + ' ' + pending.title + ' · ' +
                product.price + ' ' + currency);
            get('status').tabIndex = -1;
            get('status').focus();
            pending = null;
        } catch (err) {
            review(false);
            text('problem', err.hint || i18n('未能确认上架结果，请先关闭窗口并刷新套餐，核对是否已入库。'));
            get('problem').scrollIntoView({block: 'nearest', behavior: 'instant'});
        } finally {
            publishing = false;
            get('back').disabled = get('close').disabled = get('publish').disabled = false;
            text('progress');
        }
    });
    function back() {
        if (publishing) return;
        review(false);
        field('price').focus();
    }
    dialog.addEventListener('cancel', event => {
        if (publishing || pending) {
            event.preventDefault();
            back();
        }
    });
    get('back').addEventListener('click', back);
    get('close').addEventListener('click', () => { if (!publishing) dialog.close(); });
    get('refresh').addEventListener('click', load);
    get('change').addEventListener('click', () => { authorization(true); get('key').focus(); });
    get('cancel').addEventListener('click', () => { authorization(false); get('change').focus(); load(); });
    get('tools').addEventListener('click', () => window.MaplePassPanel.open(account));
    get('upgrades').addEventListener('click', () => window.MaplePassPanel.open(account, 'config'));
    $(document).one('pjax:beforeReplace.mapleDesk', () => {
        ctrl.abort();
        get('key').value = '';
        dialog.close();
        upgrade.close();
        window.MaplePassPanel?.close();
    });
    load();
}();
