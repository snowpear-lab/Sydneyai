!function () {
    const form = $('#feishu-settings');
    const buttons = form.find('button');
    const callback = form.find('#feishu-callback');
    callback.val(new URL(callback.val(), window.location.origin).href);

    function post(action, data, saved) {
        buttons.prop('disabled', true);
        const finish = () => buttons.prop('disabled', false);
        util.post({
            url: `/admin/api/feishu/${action}`,
            data,
            done: response => {
                finish();
                if (saved) saved();
                message.success(response.msg);
            },
            error: response => { finish(); message.error(response.msg || '请求失败'); },
            fail: () => { finish(); message.error('网络异常，请稍后重试'); }
        });
    }

    form.off('.feishuSettings').on('submit.feishuSettings', event => {
        event.preventDefault();
        const fields = form.find('input[type="password"]');
        post('save', form.serializeArray(), () => {
            fields.each(function () {
                if (this.value) this.placeholder = '已设置，留空保留';
                this.value = '';
            });
        });
    });
    form.find('#feishu-test').off('.feishuSettings').on('click.feishuSettings', () => post('test', {}));
}();
