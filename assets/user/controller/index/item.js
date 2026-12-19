!function () {
    if (typeof window.__itemStockDestroy === 'function') window.__itemStockDestroy();
    const _item = getVar("_var_item");
    let stockRequestSeq = 0;
    let stockPageActive = true;

    const esc = (v) => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[c]);
    let _price = 0, _available = false;
    //抢购结束后付款区被收起，切换SKU重新查库存时不能把它又打开
    let _seckillEnded = false;
    const $vstack = $(`.vstack`), $cashPay = $(`.cash-pay`);
    const upgrade = _item?.maple_upgrade === true;
    let quote = null, quoteConfirmed = false, quoteSequence = 0, quoteExpiry = 0;
    let upgradePolling, upgradeTimer, upgradeRequest;
    const planNames = {go: 'Go', plus: 'Plus', pro5x: 'Pro 5x', pro20x: 'Pro 20x', promax: 'Pro Max'};

    function _QuoteValid() {
        return quote && Date.now() < quoteExpiry && $('#maple-agree').prop('checked') && quote.target === $('#maple-target').val();
    }

    function _ResetQuote(resetAccount = true) {
        ++quoteSequence;
        upgradeRequest?.abort();
        clearTimeout(upgradePolling);
        upgradePolling = null;
        clearTimeout(upgradeTimer);
        quote = null;
        quoteConfirmed = _available = false;
        _price = 0;
        $('.abacus .price, .item-checkout__price').text(i18n('按账号报价'));
        $('.item-checkout__next').prop('disabled', true);
        $cashPay.hide();
        $('#maple-status').text('').removeAttr('data-state');
        $('#maple-price, #maple-check, #maple-target').prop('disabled', false);
        if (resetAccount) {
            $('#maple-account').text('');
            $('#maple-target').empty();
            $('.maple-quote__row').prop('hidden', true);
        }
        if ($('.item-page').hasClass('is-checkout')) $('.item-checkout__back').trigger('click');
        _PaintPayLimits();
    }

    function _UpgradeQuote() {
        if (!upgrade) return;
        const input = document.getElementById('maple-session');
        const agree = document.getElementById('maple-agree');
        const target = document.getElementById('maple-target');
        const $status = $('#maple-status');
        let token;
        const countryName = code => {
            try { return new Intl.DisplayNames(['zh-CN'], {type: 'region'}).of(code) + ' (' + code + ')'; }
            catch (_) { return code; }
        };
        const error = text => $status.attr('data-state', 'error').text(text);
        const request = async (params, seq) => {
            upgradePolling = null;
            const controller = upgradeRequest = new AbortController();
            $('#maple-check, #maple-price, #maple-target').prop('disabled', true);
            try {
                const response = await fetch('/user/api/maple/upgradeQuote', {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                    headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
                    body: new URLSearchParams({item_id: String(_item.id), ...params})
                });
                const result = await response.json();
                if (seq !== quoteSequence || !stockPageActive) return;
                if (!response.ok || result.code !== 200) {
                    error(result.msg || i18n('查询失败，请重新检测账号'));
                    return;
                }
                const data = result.data;
                token = data.token;
                if (data.status === 'checking' || data.status === 'quoting') {
                    $status.text(i18n(data.status === 'checking' ? '正在检测账号和账单地区…' : '正在查询升级价格…'));
                    upgradePolling = setTimeout(() => request({maple_quote_token: token}, seq), 2000);
                    return;
                }
                if (data.status === 'select') {
                    input.value = '';
                    input.placeholder = i18n('已检测账号，粘贴新会话可更换账号');
                    $('#maple-account').text(countryName(data.country) + ' · ' + i18n('当前套餐') + ' ' + planNames[data.source]);
                    target.replaceChildren(...data.targets.map(key => new Option(planNames[key], key)));
                    $('.maple-quote__row').prop('hidden', false);
                    $status.text('');
                    target.focus();
                } else if (data.status === 'ready' && data.target === target.value && +data.amount > 0 && data.remaining > 0) {
                    quote = data;
                    quoteExpiry = Date.now() + data.remaining * 1000;
                    _price = data.amount;
                    _available = true;
                    $('.abacus .price, .item-checkout__price').text(_money(_price));
                    $('.item-checkout__next').prop('disabled', false);
                    const until = new Date(quoteExpiry).toLocaleTimeString('zh-CN', {hour12: false});
                    $status.text(i18n('升级至') + ' ' + planNames[quote.target] + ' · ' + _money(_price) + ' · ' + i18n('报价有效至') + ' ' + until);
                    _PaintPayLimits();
                } else {
                    throw new Error();
                }
                upgradeTimer = setTimeout(() => {
                    _ResetQuote();
                    error(i18n('报价或授权已过期，请重新检测账号'));
                }, data.remaining * 1000);
            } catch (err) {
                if (seq === quoteSequence && err.name !== 'AbortError') error(i18n('查询失败，请稍后重试'));
            } finally {
                if (seq === quoteSequence && !upgradePolling) $('#maple-check, #maple-price, #maple-target').prop('disabled', false);
            }
        };
        input.addEventListener('input', () => _ResetQuote());
        agree.addEventListener('change', () => _ResetQuote());
        target.addEventListener('change', () => _ResetQuote(false));
        $('#maple-check').on('click', () => {
            const session = input.value.trim();
            if (!session) { error(i18n('请先填写本人授权会话')); input.focus(); return; }
            if (!agree.checked) { error(i18n('请先确认账号授权')); agree.focus(); return; }
            _ResetQuote();
            $status.text(i18n('正在检测账号和账单地区…'));
            request({secret_payload: session, authorized: '1'}, quoteSequence);
        });
        $('#maple-price').on('click', () => {
            if (!token || !target.value || !agree.checked) return;
            _ResetQuote(false);
            $status.text(i18n('正在查询升级价格…'));
            request({maple_quote_token: token, targetPlan: target.value}, quoteSequence);
        });
        _ResetQuote();
    }
    //单笔限额(#1129)：只登记有限额的支付方式；询价进行中(_pricing)不拦，交给服务端判断
    const _payLimits = {};
    const _payFees = {};
    let _pricing = false, _pricingSeq = 0;

    function _validateRequiredWidgets() {
        for (const widget of $vstack.find('[data-widget-required]')) {
            const fields = [...widget.querySelectorAll('input:enabled, select:enabled, textarea:enabled')];
            const field = fields[0];
            const choice = field?.type === 'radio' || field?.type === 'checkbox';
            const missing = choice
                ? !fields.some(input => input.checked && input.value.trim() !== '')
                : !field || field.value.trim() === '';
            if (missing) {
                const label = widget.dataset.widgetRequired;
                if (!field) {
                    message.error(i18n('必填控件不可用：') + label);
                    return false;
                }
                const prompt = choice || field.tagName === 'SELECT' ? i18n('请选择') : i18n('请填写');
                if (!field.getClientRects().length) $('.item-checkout__back').trigger('click');
                field.setCustomValidity(prompt + label);
                field.reportValidity();
                field.setCustomValidity('');
                return false;
            }
        }
        return true;
    }

    function _getPostData() {
        let post = util.arrayToObject($vstack.serializeArray());
        post["item_id"] = _item.id;

        if (!util.isEmptyOrNotJson(_item?.config?.category)) {
            //商品分类
            post["race"] = $(`.switch-race.is-primary`).data("sku");
        }

        //获取SKU
        if (!util.isEmptyOrNotJson(_item?.config?.sku)) {
            for (const name in _item?.config?.sku) {
                const $sku = $(`.switch-sku[data-sku="${name}"].is-primary`);
                post["sku"] = post["sku"] || {};
                post["sku"][name] = $sku.data("value");
            }
        }

        return post;
    }

    function _publicPostData(includeInvoiceType = false) {
        const post = _getPostData();
        Object.keys(post).forEach(key => {
            if (key === 'password' || key === 'authSessionJson' || (key.startsWith('dj_invoice_') && (!includeInvoiceType || key !== 'dj_invoice_type'))) {
                delete post[key];
            }
        });
        return post;
    }

    function _Invoice() {
        const $type = $('#invoice-type');
        if (!$type.length) return;
        $type.on('change', function () {
            const value = String($(this).val() || '');
            const $fields = $('.invoice-fields');
            $fields.prop('hidden', !value);
            $fields.find('input').prop('disabled', !value);
            $fields.find('.invoice-special').prop('hidden', value !== 'special')
                .find('input').prop('disabled', value !== 'special');
            $('input[name=dj_invoice_fee_expected]').val('');
            $('.invoice-fee').text('');
            _Abacus();
        });
    }

    //算盘
    function _Abacus(error = null) {
        if (upgrade) return;
        //商品默认价格
        const $price = $(`.abacus .price`);
        //远程加载价格
        $price.html(`<i class="fa-duotone fa-regular fa-spinner-third icon-spin fs-6"></i>`);
        const seq = ++_pricingSeq;
        _pricing = true;
        _PaintPayLimits();

        util.post({
            url: "/user/api/index/valuation",
            data: _publicPostData(true),
            done: res => {
                if (seq !== _pricingSeq) return;
                $price.html(`<span class="unit">${format.currencySymbol()}</span>${format.amountRemoveTrailingZeros(res.data.price)}`);
                $('.item-checkout__price').text(format.currencySymbol() + format.amountRemoveTrailingZeros(res.data.price));
                _price = res.data.price;
                _available = true;
                _pricing = false;
                if ($('#invoice-type').val()) {
                    $('input[name=dj_invoice_fee_expected]').val(res.data.invoice_fee);
                    $('.invoice-fee').text(`${i18n('已包含开票费')} ${format.currencySymbol()}${res.data.invoice_fee}`);
                }
                _PaintPayLimits();
            },
            loader: false,
            error: d => {
                if (seq !== _pricingSeq) return;
                _pricing = false;
                if ($('#invoice-type').val()) {
                    _available = false;
                    $('input[name=dj_invoice_fee_expected]').val('');
                    $('.invoice-fee').text(d.msg || i18n('开票费用暂时无法获取'));
                }
                typeof error === "function" && error(d);
                $price.html(`<span class="unit">${format.currencySymbol()}</span>${format.amountRemoveTrailingZeros(_price)}`);
                _PaintPayLimits();
            },
            fail: () => {
                if (seq !== _pricingSeq) return;
                _pricing = false;
                _available = false;
                $('input[name=dj_invoice_fee_expected]').val('');
                $('.invoice-fee').text(i18n('价格获取失败，请重试'));
                $price.text(i18n('价格获取失败'));
                _PaintPayLimits();
            }
        });

        _SetWholesaleMsg();
    }

    function _SnapUp() {
        if (_item.seckill_status != 1) {
            return;
        }

        //抢购逻辑
        const $snapUp = $(`.snap-up`);

        const startTime = _item.seckill_start_time;
        const endTime = _item.seckill_end_time;

        util.timer(() => {
            return new Promise(resolve => {
                const now = new Date().getTime();

                if (new Date(startTime).getTime() > now) {
                    //未开始
                    const t = format.expireTime(startTime);
                    t && $snapUp.addClass("badge-soft-info").html(`${i18n('离抢购开始还剩')}${t}`);
                    resolve(true);
                } else if (new Date(endTime).getTime() > now) {
                    //已开始
                    const t = format.expireTime(endTime);
                    t && $snapUp.removeClass("badge-soft-info").addClass("badge-soft-primary").html(`${i18n('抢购结束还剩')}${t}`);
                    resolve(true);
                } else {
                    //已结束
                    $snapUp.removeClass("badge-soft-success").addClass("badge-soft-muted").html(`${i18n('抢购已结束')}`);
                    _seckillEnded = true;
                    $cashPay.fadeOut(150);
                    $('.item-checkout__next').prop('disabled', true);
                    resolve(false);
                }
                $snapUp.show();
            });
        }, 1000, true)
    }

    function _Coupon() {
        $(`.vstack input[name=coupon]`).change(function () {
            _Abacus(d => {
                message.error(d.msg);
                $(this).val("");
            });
        });
    }

    function _SwitchRace() {
        const $switchRace = $(`.switch-race`);

        $switchRace.click(function () {
            $switchRace.removeClass("is-primary");
            $(this).addClass("is-primary");
            _Abacus();
            _GetStock();
        });
    }

    function _SwitchSku() {
        if (!util.isEmptyOrNotJson(_item?.config?.sku)) {
            for (const name in _item?.config?.sku) {
                const $sku = $(`.switch-sku[data-sku="${name}"]`);
                $sku.click(function () {
                    $sku.removeClass("is-primary");
                    $(this).addClass("is-primary");
                    _Abacus();
                    _GetStock();
                });
            }
        }
    }

    function _ChangeNum() {
        const $input = $(`input[name=num]`);
        const minimum = 1;

        $input.on('change', function () {
            if (minimum > 0 && $(this).val() < minimum) {
                $(this).val(minimum);
            }
            if (_item.maximum > 0 && $(this).val() > _item.maximum) {
                $(this).val(_item.maximum);
            }

            _Abacus();
        });

        $(`.change-num-sub`).click(function () {
            $input.val(Math.max(minimum || 1, (+$input.val() || 1) - 1)).trigger('change');
        });

        $(`.change-num-add`).click(function () {
            $input.val(Math.max(1, (+$input.val() || 1) + 1)).trigger('change');
        });
    }

    function _SetWholesaleMsg() {
        const $qtyGroup = $(`.qty-group`);
        $(`.wholesale-table`).remove();
        const html = `<table class="table wholesale-table mt-1 mb-0"><thead><tr><th scope="col">${i18n('批发数量')}</th><th scope="col">${i18n('单价')}</th></tr></thead><tbody>[body]</tbody></table>`;
        if (!util.isEmptyOrNotJson(_item?.config?.category)) {
            const sku = $(`.switch-race.is-primary`).data('sku');
            //分类批发
            if (_item?.config?.category_wholesale?.hasOwnProperty(sku)) {
                let body = ``;
                for (const k in _item.config.category_wholesale[sku]) {
                    body += `<tr><td>${esc(k)}</td><td>${esc(format.currencySymbol())}${esc(_item.config.category_wholesale[sku][k])}</td></tr>`;
                }
                $qtyGroup.after(html.replace("[body]", body));
            }
            return;
        }

        if (!util.isEmptyOrNotJson(_item?.config?.wholesale)) {
            let body = ``;
            for (const k in _item.config.wholesale) {
                body += `<tr><td>${esc(k)}</td><td>${esc(format.currencySymbol())}${esc(_item.config.wholesale[k])}</td></tr>`;
            }
            $qtyGroup.after(html.replace("[body]", body));
        }
    }

    function _GetStock() {
        if (upgrade) return;
        const $itemStock = $(`.item-stock`);
        const seq = ++stockRequestSeq;
        util.post({
            url: "/user/api/index/stock",
            data: _publicPostData(),
            done: res => {
                if (!stockPageActive || seq !== stockRequestSeq) return;
                if (Number(res.data.stock_state) === 0) {
                    $cashPay.fadeOut(150);
                    $('.item-checkout__next').prop('disabled', true);
                    $itemStock.removeClass('badge-soft-success badge-soft-warning').addClass('badge-soft-danger').text(i18n('售罄')).show();
                    return;
                }

                const lowStock = Number(res.data.stock_state) === 1;
                $itemStock.removeClass('badge-soft-danger badge-soft-success badge-soft-warning')
                    .addClass(lowStock ? 'badge-soft-warning' : 'badge-soft-success')
                    .text(i18n(Number(res.data.stock_state) === -1 ? '库存待确认' : lowStock ? '库存少量' : '库存充足')).show();
                //抢购结束也会把付款区收起来，那是另一码事——不能因为这个SKU有货就把它又打开，
                //否则切一下SKU就能给已经结束的秒杀下单
                if (!_seckillEnded) {
                    $cashPay.fadeIn(150);
                    $('.item-checkout__next').prop('disabled', false);
                }
            },
            loader: false
        });
    }

    function _CaptchaRefresh() {
        const baseSrc = '/user/captcha/image?action=trade';
        $('.captcha-img').attr('src', baseSrc + '&_t=' + Date.now());
    }

    function _Checkout() {
        const $checkout = $('.item-checkout');
        if (!$checkout.length) return;
        $vstack.on('submit', event => event.preventDefault());
        $('.item-checkout__next').on('click', function () {
            if (upgrade && !_QuoteValid()) {
                message.error(i18n('请先查询有效的升级报价'));
                return;
            }
            if (!_validateRequiredWidgets()) return;
            const invalid = $vstack.find('input, select, textarea').not($checkout.find('input, select, textarea'))
                .filter(function () { return this.willValidate && !this.checkValidity(); }).get(0);
            if (invalid) {
                invalid.reportValidity();
                return;
            }
            $('.item-checkout__quantity').text($('input[name=num]').val());
            const selections = $('.switch-race.is-primary, .switch-sku.is-primary').map(function () {
                return $(this).clone().children().remove().end().text().trim();
            }).get();
            if (upgrade) {
                quoteConfirmed = true;
                $cashPay.show();
                selections.push(quote.country + ' · ' + planNames[quote.source] + ' → ' + planNames[quote.target]);
            }
            $('.item-checkout__sku').text(selections.join(' / '));
            $('.item-checkout__price').text(_available ? _money(_price) : i18n('正在计算'));
            $checkout.prop('hidden', false);
            $('.item-page').addClass('is-checkout');
            window.scrollTo(0, 0);
            $('.item-checkout__back').trigger('focus');
        });
        $('.item-checkout__back').on('click', function () {
            quoteConfirmed = false;
            $checkout.prop('hidden', true);
            $('.item-page').removeClass('is-checkout');
            $('.item-checkout__next').trigger('focus');
        });
    }

    function _RegisterCaptchaRefresh() {
        $('.captcha-img').click(() => {
            _CaptchaRefresh();
        });
    }

    //单笔限额：min/max 为 0 或缺省(旧版服务端)即不限，两头都不限的返回 null
    function _PayLimit(item) {
        const amount = v => Number.isFinite(+v) && +v > 0 ? +v : 0;
        const min = amount(item.min_amount), max = amount(item.max_amount);
        if (!min && !max) {
            return null;
        }
        return {name: i18n(item.name), min, max, cost: Number.isFinite(+item.cost) ? +item.cost : 0, percent: item.cost_type == 1};
    }

    //与服务端同一口径：按含手续费的实付金额判断，免费单不受限；超限返回 {over, amount}
    function _PayBreach(limit, base) {
        base = +base;
        if (!limit || !(base > 0)) {
            return null;
        }
        //百分比手续费服务端 bcmul 截断到分，先取 6 位小数消掉浮点误差再截断
        const fee = limit.percent ? Math.trunc(Math.round(base * limit.cost * 1e6) / 1e4) / 100 : limit.cost;
        const amount = Math.round((base + fee) * 100) / 100;
        if (limit.max > 0 && amount > limit.max) {
            return {over: true, amount};
        }
        if (limit.min > 0 && amount < limit.min) {
            return {over: false, amount};
        }
        return null;
    }

    const _money = v => format.currencySymbol() + format.amountRemoveTrailingZeros(v);
    const _fill = (text, vars) => text.replace(/\{(\w+)\}/g, (m, k) => vars.hasOwnProperty(k) ? vars[k] : m);

    function _UpgradePayable(fee) {
        const base = Number(_price);
        const cost = !fee || fee.system ? 0 : fee.percent
            ? Math.trunc(Math.round(base * fee.cost * 1e6) / 1e4) / 100 : fee.cost;
        return (Math.round((base + cost) * 100) / 100).toFixed(2);
    }

    function _PayFeeHint(fee) {
        if (!fee || fee.system || fee.cost <= 0) {
            return _fill(i18n('手续费 {amount}'), {amount: _money(0)});
        }
        if (_available && !_pricing && +_price <= 0) {
            return _fill(i18n('手续费 {amount}（本单免收）'), {amount: _money(0)});
        }
        const value = fee.percent
            ? `${Number((fee.cost * 100).toFixed(6))}%`
            : _money(Math.trunc(fee.cost * 100 + 1e-7) / 100);
        return _fill(i18n('手续费 {amount}'), {amount: value});
    }

    function _PayHint(limit, breach) {
        if (breach) {
            return breach.over ? _fill(i18n('超出上限 {amount}'), {amount: _money(limit.max)}) : _fill(i18n('低于下限 {amount}'), {amount: _money(limit.min)});
        }
        if (limit.min && limit.max) {
            return _fill(i18n('单笔 {min}–{max}'), {min: _money(limit.min), max: _money(limit.max)});
        }
        return limit.max ? _fill(i18n('单笔最高 {amount}'), {amount: _money(limit.max)}) : _fill(i18n('单笔最低 {amount}'), {amount: _money(limit.min)});
    }

    function _PayReason(limit, breach) {
        const vars = {name: limit.name, limit: _money(breach.over ? limit.max : limit.min), amount: _money(breach.amount)};
        return breach.over ? _fill(i18n('{name} 单笔最高 {limit}，本次需支付 {amount}，请更换其他支付方式'), vars) : _fill(i18n('{name} 单笔最低 {limit}，本次需支付 {amount}，请更换其他支付方式'), vars);
    }

    //状态样式与 recharge.js、acg.js 共用同一个 id，只认 acg-pay-* 自有类，套在哪个主题的按钮上都不改原有外观
    function _PayLimitStyle() {
        if (document.getElementById('acg-item-pay-fee-style')) {
            return;
        }
        const style = document.createElement('style');
        style.id = 'acg-item-pay-fee-style';
        style.textContent = '.acg-pay-label{display:inline-block;min-width:0;max-width:100%;vertical-align:middle;text-align:start}' +
            '.acg-pay-name{display:block;overflow:hidden;text-overflow:ellipsis}' +
            '.acg-pay-limit{display:block;margin-top:2px;font-size:11px;font-size:max(11px,.78em);font-weight:500;line-height:1.3;letter-spacing:0;white-space:normal;opacity:.66;font-variant-numeric:tabular-nums}' +
            '.acg-pay-limit:empty{display:none}' +
            '.acg-pay-fee{display:block;margin-top:2px;font-size:11px;font-size:max(11px,.78em);font-weight:500;line-height:1.3;letter-spacing:0;white-space:normal;opacity:.78;font-variant-numeric:tabular-nums}' +
            '.acg-pay-limited>img,.acg-pay-limited .acg-pay-name,.acg-pay-limit{transition:opacity .2s ease,filter .2s ease,color .2s ease}' +
            '.acg-pay-limited{vertical-align:middle}' +
            ':has(>.acg-pay-limited)>*{vertical-align:middle}' +
            '.acg-pay-off{cursor:not-allowed!important}' +
            '.acg-pay-off>img,.acg-pay-off .acg-pay-name{opacity:.42;filter:grayscale(1)}' +
            '.acg-pay-off .acg-pay-limit{opacity:1;color:#c8383e;color:color-mix(in srgb,#e5484d 74%,currentColor)}' +
            '.acg-pay-off::after{filter:opacity(.45)}' +
            '.acg-pay-off:hover,.acg-pay-off:active{transform:none!important}' +
            '@media (prefers-reduced-motion:reduce){.acg-pay-limited>img,.acg-pay-limited .acg-pay-name,.acg-pay-limit{transition:none}}';
        document.head.appendChild(style);
    }

    //每次询价后按当前总价重算；首次询价回来之前只显示范围、不置灰
    function _PaintPayLimits() {
        $(`.pay-list .pay.acg-pay-limited`).each(function () {
            const limit = _payLimits[$(this).attr("data-id")];
            const breach = _available ? _PayBreach(limit, _price) : null;
            $(this).toggleClass("acg-pay-off", !!breach)
                .attr("aria-disabled", breach ? "true" : null)
                .attr("title", breach ? _PayReason(limit, breach) : null)
                .find(".acg-pay-limit").text(limit ? _PayHint(limit, breach) : "");
            const fee = _payFees[$(this).attr("data-id")];
            $(this).find(".acg-pay-fee").text(upgrade && _available
                ? i18n('实付') + ' ' + _money(_UpgradePayable(fee)) + ' · ' + _PayFeeHint(fee) : _PayFeeHint(fee));
        });
    }

    //<a> 没有 href 键盘够不着：补了 tabindex，回车/空格等同点击
    function _PayKey(e) {
        if ((e.key === "Enter" || e.key === " ") && !e.repeat) {
            e.preventDefault();
            this.click();
        }
    }

    function _SetPayList() {
        const $payList = $(`.pay-list`);
        util.post({
            url: `/user/api/index/pay?itemId=${_item.id}`,
            done: res => {
                res.data.forEach(item => {
                    const limit = _PayLimit(item), name = esc(i18n(item.name));
                    limit && (_payLimits[String(item.id)] = limit);
                    _payFees[String(item.id)] = {
                        cost: Number.isFinite(+item.cost) ? Math.max(0, +item.cost) : 0,
                        percent: item.cost_type == 1,
                        system: item.handle === '#system'
                    };
                    $(`<a class="pay acg-pay-limited" data-id="${esc(item.id)}" role="button" tabindex="0"><img src="${esc(item.icon)}"><span class="acg-pay-label"><span class="acg-pay-name">${name}</span><small class="acg-pay-limit"></small><small class="acg-pay-fee"></small></span></a>`)
                        .on("keydown", _PayKey).appendTo($payList);
                });
                _PayLimitStyle();
                _PaintPayLimits();
            },
            loader: false
        });

        $(document).off('click.itemPayment').on('click.itemPayment', '.pay-list .pay', function () {
            if (upgrade && (!quoteConfirmed || !_QuoteValid())) {
                message.error(i18n('升级报价失效，请重新查询并确认'));
                return;
            }
            if (!_validateRequiredWidgets()) return;
            const invalid = $('.item-checkout').find('input, select, textarea')
                .filter(function () { return this.willValidate && !this.checkValidity(); }).get(0);
            if (invalid) {
                invalid.reportValidity();
                return;
            }
            if ($('#invoice-type').val() && (_pricing || !_available || !$('input[name=dj_invoice_fee_expected]').val())) {
                message.error(i18n('请等待开票费用计算完成'));
                return;
            }
            //超出单笔限额：直接说明原因、不去下单
            const limit = _payLimits[$(this).attr("data-id")];
            const breach = _available && !_pricing ? _PayBreach(limit, _price) : null;
            if (breach) {
                message.error(_PayReason(limit, breach));
                return;
            }

            let post = _getPostData();
            post["pay_id"] = $(this).data("id");
            if (upgrade) {
                Object.assign(post, {
                    maple_quote_token: quote.token, maple_confirmed: '1', maple_expected: quote.amount,
                    maple_target: quote.target, maple_country: quote.country,
                    maple_payable: _UpgradePayable(_payFees[String(post.pay_id)])
                });
            }
            util.post("/user/api/order/trade", post, res => {
                // 待发货时 secret 是等待提示，优先打开本单的购买记录或查单页。
                if (res.data.delivery_pending) {
                    window.location.href = res.data.url || '/user/index/query?tradeNo=' + encodeURIComponent(res.data.tradeNo);
                    return;
                }

                if (post["pay_id"] == 1 || !res.data.url) {
                    treasure.show(res.data.tradeNo, res.data.secret, res.data.leave_message, res.data.delivery_files);
                    return;
                }

                window.location.href = res.data.url;
            }, error => {
                message.error(error.msg);
                _CaptchaRefresh();
            });
        });
    }

    function _OptionalCard() {
        const $OptionalCard = $(`.optional-card`);
        let table;

        $OptionalCard.click(() => {
            component.popup({
                submit: (data, index) => {
                    const selections = table.getSelections();
                    if (selections.length == 0) {
                        $(`input[name=card_id]`).val("");
                        $OptionalCard.html(`${i18n('未自选')},${i18n('将随机发货')}`);
                    } else {
                        const draftPremium = selections[0].draft_premium > 0 ? selections[0].draft_premium : _item.draft_premium;

                        $OptionalCard.html(`${draftPremium > 0 ? `<span class="text-primary me-1">« ${esc(format.currencySymbol())}${esc(draftPremium)} »</span> ` : ''}${esc(selections[0].draft)}`);
                        $(`input[name=card_id]`).val(selections[0].id);
                    }

                    layer.close(index);
                    _Abacus();
                },
                tab: [
                    {
                        name: `<i class="fa-duotone fa-regular fa-list-radio"></i> ${i18n('自助选号')}`,
                        form: [
                            {
                                name: "sku",
                                type: "custom",
                                complete: (popup, dom) => {
                                    const where = _publicPostData();
                                    dom.html(`<div class="mcy-card"><table id="shop-selection-table"></table></div>`);
                                    table = new Table("/user/api/index/card", dom.find('#shop-selection-table'));
                                    table.setPagination(10, [10, 20, 30]);
                                    table.setColumns([
                                        {checkbox: true},
                                        {field: 'draft', title: '剧透内容'},
                                        {
                                            field: 'draft_premium', title: '溢价', formatter: _ => {
                                                if (_ == 0) {
                                                    if (_item.draft_premium > 0) {
                                                        return format.badge(format.currencySymbol() + _item.draft_premium, "a-badge-primary");
                                                    }
                                                    return '-';
                                                }
                                                return format.badge(format.currencySymbol() + _, "a-badge-primary");
                                            }
                                        },
                                    ]);

                                    for (const whereKey in where) {
                                        table.setWhere(whereKey, where[whereKey]);
                                    }

                                    table.setSearch([
                                        {
                                            title: "搜索剧透内容",
                                            name: "search-draft",
                                            type: "input",
                                            width: 300
                                        }
                                    ]);

                                    table.enableSingleSelect();
                                    table.render();
                                }
                            },
                        ]
                    },
                ],
                assign: {},
                autoPosition: true,
                confirmText: `<i class="fa-duotone fa-regular fa-badge-check"></i> ${i18n('确认选号')}`,
                width: "620px"
            });
        });
    }

    function _ShareItem() {
        $(`.shared-button`).click(() => {
            util.copyTextToClipboard(_item.share_url, () => {
                layer.msg(i18n("分享链接复制成功，快去分享给朋友吧！"))
            });
        });
    }

    _SnapUp();//抢购
    _SwitchRace();
    _SwitchSku();
    _ChangeNum();
    _SetWholesaleMsg();
    _Coupon();//优惠券
    _Invoice();
    _Checkout();
    _UpgradeQuote();
    //自动询价
    _Abacus();
    //自动更新库存
    _GetStock();
    const stockTimer = window.setInterval(() => {
        if (stockPageActive && !document.hidden) _GetStock();
    }, 30000);
    function destroyItemStock() {
        stockPageActive = false;
        ++quoteSequence;
        upgradeRequest?.abort();
        clearTimeout(upgradeTimer);
        clearTimeout(upgradePolling);
        $(document).off('click.itemPayment');
        stockRequestSeq++;
        window.clearInterval(stockTimer);
        $(document).off('pjax:beforeReplace.itemStock', destroyItemStock);
        if (window.__itemStockDestroy === destroyItemStock) delete window.__itemStockDestroy;
    }
    window.__itemStockDestroy = destroyItemStock;
    $(document).off('pjax:beforeReplace.itemStock').one('pjax:beforeReplace.itemStock', destroyItemStock);
    //支付方式
    _SetPayList();
    _RegisterCaptchaRefresh();
    _OptionalCard();

    _ShareItem();
}();
