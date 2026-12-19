!function () {
    const namespace = '.mdPromotionController';
    let active = true;
    let saving = false;
    let batchSaving = false;
    if (typeof window.__mdPromotionDestroy === 'function') window.__mdPromotionDestroy();

    const escapeHtml = value => $('<div>').text(String(value ?? '')).html();
    const products = new Table('/admin/api/commodity/data', '#promotion-products');
    products.setWhere('display_scope', 1);
    products.setUpdate('/admin/api/config/promotionCommission');
    products.setColumns([
        {checkbox: true},
        {field: 'id', title: 'ID'},
        {field: 'name', title: '商品名称', formatter: value => escapeHtml($('<div>').html(String(value ?? '')).text())},
        {field: 'price', title: '商品售价', formatter: value => escapeHtml(format.currencySymbol() + format.amountRemoveTrailingZeros(value))},
        {field: 'promotion_commission', title: '每件固定返佣', type: 'input', reload: true, formatter: value => value === '-' ? '' : escapeHtml(value)},
        {field: 'promotion_profit_percent', title: '差价返佣比例（%）', type: 'input', reload: true, formatter: value => value === '-' ? '' : escapeHtml(value)},
        {field: 'category_path', title: '分类', formatter: value => escapeHtml(Array.isArray(value) && value.length ? value.join(' / ') : '—')}
    ]);
    products.setSearch([{title: '商品名称', name: 'search-name', type: 'input'}]);
    products.render();

    $('#promotion-batch-mode').on('change' + namespace, function () {
        const mode = $(this).val();
        $('#promotion-batch-value-label').toggle(mode !== 'reset');
        $('#promotion-batch-value').attr('placeholder', mode === 'percent' ? '输入百分比' : '输入每件金额');
        if (mode === 'percent') $('#promotion-batch-value').attr('max', '100');
        else $('#promotion-batch-value').removeAttr('max');
    });
    $('#promotion-batch-apply').on('click' + namespace, function () {
        if (!active || batchSaving) return;
        const ids = products.getSelectionIds();
        if (!ids.length) { message.error('请先勾选商品'); return; }
        const mode = $('#promotion-batch-mode').val();
        const value = String($('#promotion-batch-value').val() || '').trim();
        if (mode !== 'reset' && (!/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/.test(value)
            || (mode === 'percent' && Number(value) > 100))) {
            message.error(mode === 'percent' ? '请输入 0 至 100 的比例，最多两位小数' : '请输入非负金额，最多两位小数');
            return;
        }
        batchSaving = true;
        const button = $(this).prop('disabled', true);
        const finish = () => { if (active) { batchSaving = false; button.prop('disabled', false); } };
        util.post({
            url: '/admin/api/config/promotionCommissionBatch',
            data: {ids: JSON.stringify(ids), mode, value: mode === 'reset' ? '' : value},
            done: result => { finish(); if (active) { message.success(result.msg || '批量设置成功'); products.refresh(true); } },
            error: result => { finish(); if (active) message.error(result.msg || '批量设置失败'); },
            fail: () => { finish(); if (active) message.error('网络异常，批量设置未保存'); }
        });
    });

    $('#promotion-save').off(namespace).on('click' + namespace, function () {
        if (!active || saving) return;
        saving = true;
        const button = $(this).prop('disabled', true);
        util.post({
            url: '/admin/api/config/promotion',
            data: {promote_state: $('#promotion-state').prop('checked') ? 1 : 0},
            done: result => { if (active) { saving = false; button.prop('disabled', false); message.success(result.msg || i18n('保存成功')); } },
            error: result => { if (active) { saving = false; button.prop('disabled', false); message.error(result.msg || i18n('保存失败')); } },
            fail: () => { if (active) { saving = false; button.prop('disabled', false); message.error(i18n('网络异常，设置未保存')); } }
        });
    });

    function destroy() {
        if (!active) return;
        active = false;
        $('#promotion-save, #promotion-batch-mode, #promotion-batch-apply').off(namespace);
        $(document).off('pjax:beforeReplace' + namespace);
        if (!products.isDestroyed && typeof products.destroy === 'function') products.destroy();
        if (window.__mdPromotionDestroy === destroy) delete window.__mdPromotionDestroy;
    }
    window.__mdPromotionDestroy = destroy;
    $(document).off('pjax:beforeReplace' + namespace).one('pjax:beforeReplace' + namespace, destroy);
}();
