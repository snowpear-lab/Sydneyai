!function () {
    if (typeof window.__stockListDestroy === 'function') window.__stockListDestroy();
    const $SwitchCategory = $(`.switch-category`), $ItemList = $(`.item-list`), categoryId = getVar("CAT_ID");
    let stockListActive = true;
    let stockRefreshTimer;
    let stockGeneration = 0;

    function refreshStock() {
        window.clearTimeout(stockRefreshTimer);
        const generation = ++stockGeneration;
        if (document.hidden) {
            stockRefreshTimer = window.setTimeout(refreshStock, 30000);
            return;
        }
        // 升级商品只展示介绍，零库存不能禁用它的详情链接。
        const cards = $ItemList.find('.item-card-cell:not(.item-card-upgrade)').toArray();
        if (!cards.length) return;
        let cursor = 0;
        async function worker() {
            while (stockListActive && generation === stockGeneration && cursor < cards.length) {
                const card = cards[cursor++];
                try {
                    const response = await fetch('/user/api/index/stock', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                        body: new URLSearchParams({item_id: card.dataset.id})
                    });
                    const result = await response.json();
                    if (!stockListActive || generation !== stockGeneration || result.code !== 200) continue;
                    const state = Number(result.data.stock_state);
                    if (!Number.isFinite(state)) continue;
                    const soldOut = state === 0;
                    const $card = $(card);
                    const $body = $card.find('.acg-card').toggleClass('soldout', soldOut);
                    $card.attr('href', soldOut ? 'javascript:void(0);' : `/item/${card.dataset.id}`);
                    $card.find('.stock-status').removeClass('badge-soft-danger badge-soft-warning badge-soft-success')
                        .addClass(soldOut ? 'badge-soft-danger' : state === 1 ? 'badge-soft-warning' : 'badge-soft-success')
                        .text(i18n(soldOut ? '售罄' : state === -1 ? '库存待确认' : state === 1 ? '库存少量' : '库存充足'));
                    if (soldOut && !$body.find('.soldout-ribbon').length) {
                        $('<div class="soldout-ribbon"></div>').text(i18n('售罄')).appendTo($body);
                    } else if (!soldOut) {
                        $body.find('.soldout-ribbon').remove();
                    }
                } catch (error) {
                }
            }
        }
        Promise.all(Array.from({length: Math.min(4, cards.length)}, worker)).then(() => {
            if (stockListActive && generation === stockGeneration) {
                stockRefreshTimer = window.setTimeout(refreshStock, 30000);
            }
        });
    }
    function destroyStockList() {
        stockListActive = false;
        stockGeneration++;
        window.clearTimeout(stockRefreshTimer);
        $(document).off('pjax:beforeReplace.stockList', destroyStockList);
        if (window.__stockListDestroy === destroyStockList) delete window.__stockListDestroy;
    }
    window.__stockListDestroy = destroyStockList;
    $(document).off('pjax:beforeReplace.stockList').one('pjax:beforeReplace.stockList', destroyStockList);


    function _PushCommodityList(data) {
        $ItemList.html("");

        if (data.length == 0) {
            layer.msg(i18n("没有商品"));
            $ItemList.html(`<div style="margin-right: 10px;margin-top:10px;font-size: 1.1rem;">${i18n('没有商品')}</div>`);
            return;
        }

        data.forEach(item => {
            if (item.maple_upgrade) {
                const $card = $(`<a class="item-card-cell item-card-upgrade">
                    <div class="acg-card">
                        <img class="acg-thumb" alt="">
                        <div class="acg-body">
                            <div class="tags"><span class="badge-soft badge-soft-muted"></span></div>
                            <p class="goods-title"></p>
                            <div class="stat-row">${i18n('查看详情')}</div>
                        </div>
                    </div>
                </a>`);
                $card.attr({'href': `/item/${item.id}`, 'data-id': item.id});
                $card.find('img').attr('src', item.cover);
                $card.find('.tags span').text(i18n(item.maple_open ? '按账号报价' : '暂未开放'));
                $card.find('.goods-title').text(i18n(item.name));
                $ItemList.append($card);
                return;
            }
            const stockState = Number(item.stock_state);
            const isSoldOut = stockState === 0;
            const stockLabel = isSoldOut ? i18n('售罄') : stockState === -1 ? i18n('库存待确认') : stockState === 1 ? i18n('库存少量') : i18n('库存充足');
            const $card = $(`<a href="${!isSoldOut ? `/item/${item.id}` : `javascript:void(0);`}" class="item-card-cell" data-id="${item.id}">
          <div class="acg-card ${isSoldOut ? `soldout` : ``}">
            <div class="acg-thumb" style="background: url('${item.cover}') center/cover no-repeat;"></div>
            <div class="acg-body">
              <div class="tags">
              ${_CommodityTags(item)}
              <span class="badge-soft badge-soft-success">${item.delivery_way === 0 ? i18n('自动发货') : i18n('在线发货')}</span>
              ${item.recommend == 1 ? `<span class="badge-soft badge-soft-primary">${i18n('推荐')}</span>` : ``}
              </div>
              <p class="goods-title">${i18n(item.name)}</p>
              <div class="stat-row mb-1" style="flex-wrap:wrap;gap:6px">
                <div class="price"><span class="unit">${format.currencySymbol()}</span>${item.price}</div>
                <span class="badge-soft stock-status ${isSoldOut ? 'badge-soft-danger' : stockState === 1 ? 'badge-soft-warning' : 'badge-soft-success'}">${stockLabel}</span>
              </div>
            </div>
            ${isSoldOut ? `<div class="soldout-ribbon">${i18n('售罄')}</div>` : ``}
          </div>
        </a>`);
            const bulk = item.bulk_price;
            if (bulk) {
                const amount = format.currencySymbol() + format.amountRemoveTrailingZeros(bulk.unit_price);
                const $row = $('<div class="bulk-price">').appendTo($card.find('.acg-body'));
                $('<span>').text(i18n('满{n}件批发价').replace('{n}', bulk.quantity)).appendTo($row);
                const unit = bulk.from ? i18n('{price}/件起') : i18n('{price}/件');
                $('<strong>').text(unit.replace('{price}', amount)).appendTo($row);
            }
            $ItemList.append($card);
        });
        refreshStock();
    }

    //商品标签（#807）：后台配置的彩色标签，排在系统徽章之前
    function _CommodityTags(item) {
        const tags = Array.isArray(item && item.tags) ? item.tags : [];
        if (!tags.length) return '';
        const esc = v => $('<i>').text(String(v == null ? '' : v)).html();
        return tags.map(t => {
            const text = String((t && t.text) || '').trim();
            if (!text) return '';
            const color = String((t && t.color) || 'red');
            return `<span class="acg-tag acg-tag--${esc(color)}">${esc(text)}</span>`;
        }).join('');
    }

    function _SwitchCategory(id, link = false) {
        $SwitchCategory.removeClass("is-primary");
        $(`a[data-id=${id}]`).addClass("is-primary");
        if (link) {
            history.pushState(null, '', `/cat/${id}`);
        }
        trade.getCommodityList({
            categoryId: id,
            done: data => {
                _PushCommodityList(data);
            }
        });
    }


    function _Search(keywords) {
        if (keywords == '') {
            layer.msg(i18n("请输入要搜索的商品名称关键词"));
            return;
        }

        $SwitchCategory.removeClass("is-primary");

        trade.getCommodityList({
            keywords: keywords,
            done: data => {
                _PushCommodityList(data);
            }
        });
    }


    //初次加载
    _SwitchCategory(categoryId > 0 ? categoryId : $SwitchCategory.first().data("id"));


    $SwitchCategory.click(function () {
        if ($(this).hasClass("is-primary")) {
            return;
        }
        _SwitchCategory($(this).data("id"), true);
    });


    $('.item-search-input').on('keypress', function (e) {
        if (e.which === 13) { // 或者 e.key === "Enter"
            _Search($(this).val());
        }
    });
}();
