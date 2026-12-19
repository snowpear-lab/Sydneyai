!function () {
    const namespace = '.mdAgentBenefitsController';
    let active = true;
    let saving = false;
    if (typeof window.__mdAgentBenefitsDestroy === 'function') window.__mdAgentBenefitsDestroy();

    const buttons = $('#agent-benefits-save, #agent-benefits-save-bottom');
    buttons.off(namespace).on('click' + namespace, function () {
        if (!active || saving) return;
        saving = true;
        const button = buttons.prop('disabled', true);
        util.post({
            url: '/admin/api/config/agentBenefits',
            data: Object.fromEntries($('#agent-benefits-form').serializeArray().map(field => [field.name, field.value])),
            done: result => { if (active) { saving = false; button.prop('disabled', false); message.success(result.msg || i18n('保存成功')); } },
            error: result => { if (active) { saving = false; button.prop('disabled', false); message.error(result.msg || i18n('保存失败')); } },
            fail: () => { if (active) { saving = false; button.prop('disabled', false); message.error(i18n('网络异常，设置未保存')); } }
        });
    });

    function destroy() {
        if (!active) return;
        active = false;
        buttons.off(namespace);
        $(document).off('pjax:beforeReplace' + namespace);
        if (window.__mdAgentBenefitsDestroy === destroy) delete window.__mdAgentBenefitsDestroy;
    }
    window.__mdAgentBenefitsDestroy = destroy;
    $(document).off('pjax:beforeReplace' + namespace).one('pjax:beforeReplace' + namespace, destroy);
}();
