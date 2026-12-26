!function () {
    'use strict';
    const host = document.getElementById('maple-upgrade');
    if (!host) return;
    const get = id => document.getElementById('upgrade-' + id);
    const itemId = host.dataset.id;
    const names = {free: 'Free', go: 'Go', plus: 'Plus', pro5x: 'Pro 5x', pro20x: 'Pro 20x', promax: 'Pro Max'};
    const planName = key => names[key] || key;
    const money = value => format.currencySymbol() + format.amountRemoveTrailingZeros(value);
    const session = get('session'), agree = get('agree'), target = get('target');
    const plans = target.dataset.targets.split(',');
    const buttons = [get('check'), get('price'), target];
    let token = null, quote = null, expiry = 0, sequence = 0, submitting = false, methods = [];
    let polling, timer, controller;

    function status(text = '', error = false) {
        const node = get('status');
        node.textContent = text;
        if (error) node.dataset.state = 'error';
        else delete node.dataset.state;
    }

    function region(code) {
        try {
            return new Intl.DisplayNames(['zh-CN'], {type: 'region'}).of(code) + ' (' + code + ')';
        } catch (_) {
            return code;
        }
    }

    const valid = () => quote && Date.now() < expiry && agree.checked && quote.target === target.value;

    function showPlans(choices, detected) {
        const selected = target.value;
        const options = choices.map(key => new Option(planName(key), key));
        const unavailable = detected && selected !== '' && !choices.includes(selected);
        if (unavailable || (!detected && choices.length > 1)) {
            const placeholder = new Option(i18n(unavailable ? '请选择可用套餐' : '自动匹配可升级套餐'), '');
            placeholder.disabled = unavailable;
            options.unshift(placeholder);
        }
        target.replaceChildren(...options);
        if (unavailable) target.value = '';
        else if (choices.includes(selected)) target.value = selected;
        get('price').hidden = !detected || !target.value;
    }

    showPlans(plans, false);

    /** 更换套餐只作废报价。更换会话或撤回同意时，连同账号检测结果一起作废。 */
    function reset(account) {
        sequence++;
        controller?.abort();
        clearTimeout(polling);
        clearTimeout(timer);
        quote = null;
        for (const node of buttons) node.disabled = false;
        get('pay').hidden = true;
        get('offer').hidden = true;
        status();
        if (account) {
            token = null;
            get('account').hidden = true;
            showPlans(plans, false);
        }
    }

    async function post(params, signal) {
        const response = await fetch('/user/api/maple/upgradeQuote', {
            method: 'POST', mode: 'same-origin', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal,
            headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            body: new URLSearchParams({item_id: itemId, ...params})
        });
        const result = await response.json();
        if (!response.ok || result.code !== 200) {
            const error = new Error();
            error.hint = result.msg;
            throw error;
        }
        return result.data;
    }

    async function query(params, seq) {
        controller = new AbortController();
        for (const node of buttons) node.disabled = true;
        let waiting = false;
        try {
            const data = await post(params, controller.signal);
            if (seq !== sequence) return;
            if (data.status === 'unsubscribed') {
                reset(true);
                session.value = '';
                status(data.message, true);
                if (data.offer) {
                    const offer = get('offer');
                    offer.href = data.offer.url;
                    offer.textContent = i18n('去购买') + ' ' + i18n(data.offer.name);
                    offer.hidden = false;
                }
                return;
            }
            if (data.status === 'checking' || data.status === 'quoting') {
                waiting = true;
                status(i18n(data.status === 'checking' ? '正在检测账号和账单地区…' : '正在查询升级价格…'));
                polling = setTimeout(() => query({maple_quote_token: data.token}, seq), 2500);
                return;
            }
            clearTimeout(timer);
            if (data.status === 'select') {
                // 账号已检测，后续只用服务端编号，页面不再保留会话。
                token = data.token;
                session.value = '';
                showAccount(data);
                showPlans(data.targets, true);
                status();
                timer = setTimeout(() => {
                    reset(true);
                    status(i18n('授权已过期，请重新检测账号'), true);
                }, data.remaining * 1000);
                if (!target.value) {
                    status(i18n('当前账号无法升级到所选套餐，请重新选择'), true);
                    target.disabled = false;
                    target.focus();
                    return;
                }
                requestPrice();
            } else if (data.status === 'ready' && data.target === target.value && +data.amount > 0 && data.remaining > 0) {
                ready(data);
            } else {
                throw new Error();
            }
        } catch (error) {
            if (seq === sequence && error.name !== 'AbortError') {
                status(error.hint || i18n('查询失败，请稍后重试'), true);
            }
        } finally {
            if (seq === sequence && !waiting) for (const node of buttons) node.disabled = false;
        }
    }

    function showAccount(data) {
        get('account').hidden = false;
        get('account').textContent = i18n('账单地区') + ' ' + region(data.country)
            + ' · ' + i18n('当前套餐') + ' ' + planName(data.source);
    }

    function requestPrice() {
        if (!token || !target.value) return;
        get('price').hidden = false;
        reset(false);
        status(i18n('正在查询升级价格…'));
        query({maple_quote_token: token, targetPlan: target.value}, sequence);
    }

    function ready(data) {
        quote = data;
        showAccount(data);
        expiry = Date.now() + data.remaining * 1000;
        get('total').textContent = planName(data.source) + ' → ' + planName(data.target) + ' · ' + money(data.amount);
        status(i18n('报价有效至') + ' ' + new Date(expiry).toLocaleTimeString('zh-CN', {hour12: false}));
        get('pay').hidden = false;
        paintMethods();
        timer = setTimeout(() => {
            reset(false);
            status(i18n('报价已过期，请重新查询价格'), true);
        }, data.remaining * 1000);
    }

    // 与服务端同一口径：百分比手续费截断到分，下单时服务端会再次核对。
    function payable(method) {
        const base = Number(quote.amount), rate = Math.max(0, Number(method.cost) || 0);
        const fee = method.handle === '#system' ? 0
            : +method.cost_type === 1 ? Math.trunc(Math.round(base * rate * 1e6) / 1e4) / 100 : rate;
        return (Math.round((base + fee) * 100) / 100).toFixed(2);
    }

    function paintMethods() {
        const list = host.querySelector('.pay-list');
        list.replaceChildren(...methods.map(method => {
            const amount = payable(method), min = +method.min_amount || 0, max = +method.max_amount || 0;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'pay';
            button.disabled = (min > 0 && +amount < min) || (max > 0 && +amount > max);
            const icon = document.createElement('img');
            icon.src = method.icon;
            icon.alt = '';
            const label = document.createElement('span');
            label.textContent = i18n(method.name);
            const total = document.createElement('small');
            total.textContent = button.disabled ? i18n('超出单笔限额') : i18n('实付') + ' ' + money(amount);
            label.append(total);
            button.append(icon, label);
            button.addEventListener('click', () => checkout(method, amount));
            return button;
        }));
        if (!methods.length) list.textContent = i18n('暂无可用的支付方式，请联系商家');
    }

    function confirmed() {
        return {
            maple_quote_token: quote.token, maple_confirmed: '1', maple_expected: quote.amount,
            maple_target: quote.target, maple_country: quote.country
        };
    }

    function refreshCaptcha() {
        const image = host.querySelector('.captcha-img');
        if (image) image.src = '/user/captcha/image?action=trade&_t=' + Date.now();
    }

    function complete(nodes) {
        const invalid = nodes.find(node => !node.checkValidity());
        invalid?.reportValidity();
        return !invalid;
    }

    function checkout(method, amount) {
        if (submitting) return;
        if (!valid()) {
            reset(false);
            status(i18n('报价已过期，请重新查询价格'), true);
            return;
        }
        const fields = [...get('pay').querySelectorAll('input')];
        if (!complete(fields)) return;
        submitting = true;
        const failed = text => {
            submitting = false;
            message.error(text);
            refreshCaptcha();
        };
        util.post({
            url: '/user/api/order/trade',
            data: {
                item_id: itemId, num: 1, pay_id: method.id,
                ...Object.fromEntries(fields.map(node => [node.name, node.value])),
                ...confirmed(), maple_payable: amount
            },
            done: res => {
                window.location.href = res.data.url || '/user/index/query?tradeNo=' + encodeURIComponent(res.data.tradeNo);
            },
            error: res => failed(res.msg),
            fail: () => failed(i18n('未收到下单结果，请先查询订单，不要重复付款')),
            cancel: () => { submitting = false; }
        });
    }

    session.addEventListener('input', () => reset(true));
    agree.addEventListener('change', () => reset(true));
    target.addEventListener('change', requestPrice);
    get('check').addEventListener('click', () => {
        const value = session.value.trim();
        const missing = !value ? session : !agree.checked ? agree : null;
        if (missing) {
            status(i18n(missing === session ? '请先填写账号会话' : '请先确认本人授权'), true);
            missing.focus();
            return;
        }
        reset(true);
        status(i18n('正在检测账号和账单地区…'));
        query({secret_payload: value, authorized: '1'}, sequence);
    });
    get('price').addEventListener('click', requestPrice);
    host.querySelector('form').addEventListener('submit', event => event.preventDefault());
    host.querySelector('.captcha-img')?.addEventListener('click', refreshCaptcha);
    util.post({
        url: '/user/api/index/pay?itemId=' + encodeURIComponent(itemId),
        loader: false,
        done: res => {
            methods = res.data;
            if (quote) paintMethods();
        }
    });
    $(document).off('pjax:beforeReplace.mapleUpgrade').one('pjax:beforeReplace.mapleUpgrade', () => {
        reset(true);
        session.value = '';
    });
}();
