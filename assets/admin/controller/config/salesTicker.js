!function () {
    const namespace = '.mdSalesTicker';
    if (typeof window.__mdSalesTickerDestroy === 'function') window.__mdSalesTickerDestroy();
    let active = true;
    let saving = false;
    let settings;
    try { settings = JSON.parse($('#sales-settings-json').val()); } catch (error) { settings = {}; }
    $('#sales-enabled').prop('checked', Number(settings.enabled) === 1);
    $('#sales-duration').val(settings.duration || 3);
    $('#sales-interval').val(settings.interval || 30);
    $('#sales-order-mode').val(settings.order_mode || 'all');
    const selectedIds = new Set((settings.order_ids || []).map(Number));
    $('.sales-order').each(function () { this.checked = selectedIds.has(Number(this.value)); });

    function addCard(card = {}) {
        const row = $('<div class="sales-card-row"></div>');
        const enabled = $('<label><span class="form-label">轮播</span><br><input type="checkbox" class="form-check-input sales-card-enabled"></label>');
        const name = $('<label class="sales-name"><span class="form-label">商品名称</span><input class="form-control sales-card-name" maxlength="200" placeholder="商品名称"></label>');
        const order = $('<label><span class="form-label">订单号</span><input class="form-control sales-card-order" maxlength="40" placeholder="订单号"></label>');
        const amount = $('<label><span class="form-label">价格</span><input class="form-control sales-card-amount" inputmode="decimal" placeholder="0.00"></label>');
        const remove = $('<button type="button" class="btn btn-light-danger sales-card-remove">删除</button>');
        enabled.find('input').prop('checked', card.enabled === undefined || Number(card.enabled) === 1);
        name.find('input').val(card.name || '');
        order.find('input').val(card.trade_no || '');
        amount.find('input').val(card.amount || '');
        row.append(enabled, name, order, amount, remove);
        $('#sales-cards').append(row);
        $('#sales-empty').hide();
    }
    (settings.cards || []).forEach(addCard);

    $('#sales-add').on('click' + namespace, () => addCard());
    $('#sales-generate').on('click' + namespace, function () {
        if ($('#sales-cards .sales-card-row').length > 95) { message.error('最多保存 100 张模拟卡片'); return; }
        const button = $(this).prop('disabled', true);
        util.post({
            url: '/admin/api/config/salesTickerProducts',
            data: {},
            done: result => {
                if (!active) return;
                button.prop('disabled', false);
                const products = Array.isArray(result.data) ? result.data : [];
                if (!products.length) { message.error('当前没有有库存的主站商品'); return; }
                for (let index = 0; index < 5; index++) {
                    const product = products[index % products.length];
                    const suffix = String(Math.floor(Math.random() * 1000000)).padStart(6, '0');
                    addCard({name: product.name, trade_no: `${new Date().getFullYear()}****${suffix}`, amount: product.price});
                }
            },
            error: result => { if (active) { button.prop('disabled', false); message.error(result.msg || '获取商品失败'); } },
            fail: () => { if (active) { button.prop('disabled', false); message.error('网络异常，获取商品失败'); } }
        });
    });
    $('#sales-cards').on('click' + namespace, '.sales-card-remove', function () {
        $(this).closest('.sales-card-row').remove();
        $('#sales-empty').toggle($('#sales-cards .sales-card-row').length === 0);
    });
    $('.sales-save').on('click' + namespace, function () {
        if (!active || saving) return;
        const cards = $('#sales-cards .sales-card-row').map(function () {
            const row = $(this);
            return {
                enabled: row.find('.sales-card-enabled').prop('checked') ? 1 : 0,
                name: row.find('.sales-card-name').val(),
                trade_no: row.find('.sales-card-order').val(),
                amount: row.find('.sales-card-amount').val()
            };
        }).get();
        const ids = $('.sales-order:checked').map(function () { return Number(this.value); }).get();
        saving = true;
        const buttons = $('.sales-save').prop('disabled', true);
        const finish = () => { if (active) { saving = false; buttons.prop('disabled', false); } };
        util.post({
            url: '/admin/api/config/salesTicker',
            data: {
                enabled: $('#sales-enabled').prop('checked') ? 1 : 0,
                duration: $('#sales-duration').val(), interval: $('#sales-interval').val(),
                order_mode: $('#sales-order-mode').val(), order_ids: JSON.stringify(ids), cards: JSON.stringify(cards)
            },
            done: result => { finish(); if (active) message.success(result.msg || '保存成功'); },
            error: result => { finish(); if (active) message.error(result.msg || '保存失败'); },
            fail: () => { finish(); if (active) message.error('网络异常，设置未保存'); }
        });
    });
    function destroy() {
        active = false;
        $('#sales-add, #sales-generate, #sales-cards, .sales-save').off(namespace);
        $(document).off('pjax:beforeReplace' + namespace);
        if (window.__mdSalesTickerDestroy === destroy) delete window.__mdSalesTickerDestroy;
    }
    window.__mdSalesTickerDestroy = destroy;
    $(document).off('pjax:beforeReplace' + namespace).one('pjax:beforeReplace' + namespace, destroy);
}();
