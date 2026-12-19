!function () {
    if (window.__recentSalesTicker) return;
    window.__recentSalesTicker = true;

    const container = document.createElement('div');
    container.className = 'recent-sale';
    container.setAttribute('aria-live', 'polite');
    document.body.appendChild(container);

    let sales = [];
    let lastId = null;
    let enabled = false;
    let duration = 3;
    let interval = 30;
    let nextAt = 0;
    let lastHiddenAt = null;
    let initialized = false;
    let seenOrders = new Set();
    let pendingOrders = [];
    let hideTimer = null;
    let polling = false;
    let showingUrgent = false;

    function onShoppingPage() {
        return /^\/(?:$|cat\/|item\/|user\/index\/(?:index|item)(?:\/|$))/.test(location.pathname);
    }

    function hideCard() {
        if (hideTimer === null) return;
        window.clearTimeout(hideTimer);
        hideTimer = null;
        container.replaceChildren();
        lastHiddenAt = Date.now();
        showingUrgent = false;
    }

    function showNext(urgent = false) {
        if (!enabled || document.hidden || !onShoppingPage()) return;
        if (urgent) {
            if (!pendingOrders.length || showingUrgent) return;
            hideCard();
        } else {
            if (hideTimer !== null || Date.now() < (lastHiddenAt === null ? nextAt : lastHiddenAt + interval * 1000)) return;
        }
        let sale;
        if (urgent) {
            sale = pendingOrders.shift();
        } else {
            if (!sales.length) return;
            let index = sales.findIndex(item => item.id === lastId) + 1;
            if (index >= sales.length) index = 0;
            sale = sales[index];
        }
        lastId = sale.id;
        showingUrgent = urgent;
        container.replaceChildren();

        const card = document.createElement('div');
        card.className = 'recent-sale__card';
        const icon = document.createElement('span');
        icon.className = 'material-icons-outlined recent-sale__icon';
        icon.textContent = 'check';
        const content = document.createElement('div');
        content.className = 'recent-sale__content';
        const header = document.createElement('div');
        header.className = 'recent-sale__header';
        const title = document.createElement('strong');
        title.textContent = i18n('交易成功');
        const time = document.createElement('span');
        const seconds = Number(sale.age_seconds) + Math.floor((Date.now() - sale.fetchedAt) / 1000);
        if (sale.demo) time.textContent = '';
        else if (seconds < 60) time.textContent = i18n('刚刚');
        else if (seconds < 3600) time.textContent = `${Math.floor(seconds / 60)}${i18n('分钟前')}`;
        else if (seconds < 86400) time.textContent = `${Math.floor(seconds / 3600)}${i18n('小时前')}`;
        else time.textContent = `${Math.floor(seconds / 86400)}${i18n('天前')}`;
        header.append(title, time);
        const order = document.createElement('strong');
        order.className = 'recent-sale__order';
        order.textContent = `${i18n('订单号')} ${sale.trade_no}`;
        const name = document.createElement('div');
        name.className = 'recent-sale__name';
        name.textContent = `${i18n('购买')}：${sale.name}`;
        const details = document.createElement('div');
        details.className = 'recent-sale__details';
        const amount = document.createElement('b');
        amount.textContent = `${format.currencySymbol()}${sale.amount}`;
        const status = document.createElement('span');
        status.textContent = sale.demo ? '' : i18n(sale.delivered ? '发货成功' : '已付款');
        details.append(amount, status);
        content.append(header, order, name, details);
        card.append(icon, content);
        container.appendChild(card);

        hideTimer = window.setTimeout(() => {
            hideCard();
            if (pendingOrders.length) showNext(true);
        }, duration * 1000);
    }

    async function poll() {
        if (polling || document.hidden || !onShoppingPage()) return;
        polling = true;
        try {
            const response = await fetch('/user/api/index/recentSales', {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store'
            });
            const result = await response.json();
            if (result.code === 200 && result.data && Array.isArray(result.data.sales)) {
                const fetchedAt = Date.now();
                enabled = result.data.enabled === true;
                duration = Number(result.data.duration) || 3;
                interval = Number(result.data.interval) || 30;
                const updated = result.data.sales.map(sale => ({...sale, fetchedAt}));
                const orderIds = new Set(updated.filter(sale => !sale.demo).map(sale => sale.id));
                if (enabled && initialized && !document.hidden && onShoppingPage()) {
                    const fresh = updated.filter(sale => !sale.demo && !seenOrders.has(sale.id) && sale.age_seconds <= 30);
                    pendingOrders.push(...fresh.reverse());
                }
                seenOrders = orderIds;
                initialized = enabled;
                sales = updated;
                pendingOrders = pendingOrders.filter(sale => orderIds.has(sale.id));
                if (!enabled) {
                    pendingOrders = [];
                    hideCard();
                } else if (pendingOrders.length) {
                    showNext(true);
                }
            }
        } catch (error) {
        } finally {
            polling = false;
        }
    }

    poll();
    window.setInterval(poll, 5000);
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) poll();
    });
    nextAt = Date.now() + 2000;
    window.setInterval(() => {
        if (document.hidden || !onShoppingPage()) {
            pendingOrders = [];
            hideCard();
            return;
        }
        showNext();
    }, 1000);
}();
