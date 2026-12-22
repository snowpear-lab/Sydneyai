!function () {
    let globalCategoryId = 0, globalCategoryName = '', _ItemTable, _CateTable;

    const roundingDict = [
        {id: 0, name: "不取整（保留小数）"},
        {id: 1, name: "四舍五入到整元"},
        {id: 2, name: "向上取整到整元"}
    ];

    const premiumTypeDict = [
        {id: 1, name: "百分比加价"},
        {id: 0, name: "固定金额加价"}
    ];

    const premiumType = rule => Number(rule?.premium_type ?? 1) === 0 ? 0 : 1;

    const premiumValue = rule => {
        if (!rule) return 0;
        return Number(premiumType(rule) === 0 ? (rule.premium_fixed ?? rule.premium) : rule.premium) || 0;
    };

    // "20%" / "+¥10.00" style label for a markup rule.
    const premiumLabel = (rule, rounding = rule?.rounding) => {
        rounding = Number(rounding || 0);
        const mark = rounding === 1 ? ` · ${i18n('四舍五入')}` : (rounding === 2 ? ` · ${i18n('向上取整')}` : '');
        const value = typeof rule === 'object' && rule !== null ? premiumValue(rule) : Number(rule || 0);
        const type = typeof rule === 'object' && rule !== null ? premiumType(rule) : 1;
        const label = type === 0
            ? `+${format.currencySymbol()}${format.amountRemoveTrailingZeros(value)}`
            : `${format.amountRemoveTrailingZeros(value)}%`;
        return `${label}${mark}`;
    };

    const premiumForm = (name, placeholder, tips, roundingTips) => [
        {
            title: "加价方式",
            name: "premium_type",
            type: "select",
            dict: premiumTypeDict,
            default: 1,
            change: form => syncPremiumUnit(form.getUnique()),
            complete: form => syncPremiumUnit(form.getUnique()),
            tips: "百分比：按售价比例加价；固定金额：每件商品在售价基础上增加固定金额。"
        },
        {
            title: "加价值",
            name: "premium",
            type: "input",
            placeholder,
            tips
        },
        {
            title: "价格取整",
            name: "rounding",
            type: "select",
            dict: roundingDict,
            default: 0,
            tips: roundingTips
        }
    ];

    const premiumAssign = rule => ({
        premium: rule ? premiumValue(rule) : '',
        premium_type: rule ? premiumType(rule) : 1,
        premium_fixed: rule ? premiumValue(rule) : 0,
        rounding: Number(rule?.rounding || 0)
    });

    const syncPremiumUnit = unique => {
        const $popup = $('.' + unique);
        const $type = $popup.find('[name=premium_type]');
        const $value = $popup.find('[name=premium]');
        if (!$type.length || !$value.length) return;
        const type = Number($type.val() ?? 1);
        $type.closest('.layui-form-item').find('.layui-form-label').text(i18n('加价方式'));
        $value.attr('placeholder', type === 0 ? '例如 10 = 每件加固定金额' : '例如 20 = 加价 20%');
    };

    const premiumPopupOpen = unique => {
        const $type = $('.' + unique).find('[name=premium_type]');
        $type.off('change.premiumUnit').on('change.premiumUnit', () => syncPremiumUnit(unique));
        syncPremiumUnit(unique);
    };

    function showCommodities(category = null) {
        globalCategoryId = category?.id ?? 0;
        globalCategoryName = category?.name ?? '';
        $('.commodity-category').text(globalCategoryName);
        $('.commodity-filter').prop('hidden', !globalCategoryId);
        // 表格会跨请求保留筛选条件，回到全部商品时必须显式传 0。
        _ItemTable.setWhere('category_id', globalCategoryId);
        _ItemTable.reload({silent: false, pageNumber: 1});
    }

    function _OpenBusinessGroup() {
        let groupId;

        $(`.business-group`).click(function () {
            groupId = $(this).data("id");
            $('.business-group').removeClass('checked');
            $(this).addClass('checked');
        });

        $(`.payButton`).click(() => {
            if (!groupId) {
                layer.msg(i18n("请先选择要开通的套餐"));
                return;
            }

            util.post("/user/api/business/purchase", {
                levelId: groupId
            }, res => {
                layer.msg(i18n("开通成功"));
                window.location.href = "/user/business/index";
            });
        });


        $('.save-config').click(() => {
            util.post("/user/api/business/saveConfig", util.arrayToObject($('.form-data').serializeArray()), res => {
                message.success("保存成功");
            });
        });

        $('.clipboard').click(function () {
            util.copyTextToClipboard($(this).data("text"), () => message.success("已复制 CNAME 地址"));
        });


        $('.category-show').click(function () {
            let status = $(this).data("state");
            util.post("/user/api/master/setCategoryAllStatus", {status: status}, res => {
                message.success("已生效");
                _CateTable.refresh();
            });
        });

        $('.commodity-all').click(() => showCommodities());
        $('.commodity-show').click(function () {
            let status = $(this).data("state");
            util.post("/user/api/master/setCommodityAllStatus", {
                status: status,
                category_id: globalCategoryId
            }, res => {
                message.success("已生效");
                _ItemTable.refresh();
            });
        });


        $('.commodity-premium').click(function () {
            const openPopup = rule => component.popup({
                submit: '/user/api/master/setCommodityAllPremium',
                tab: [
                    {
                        name: `<i class="fa-duotone fa-regular fa-hand-holding-dollar"></i> ${globalCategoryName ? `${i18n('分类加价：')}<span class="text-success">${globalCategoryName}</span>` : i18n("全店默认加价")}`,
                        form: [
                            {title: "cid", name: "category_id", type: "input", hide: true},
                            ...premiumForm(
                                "premium",
                                "0 = 不加价",
                                globalCategoryId
                                    ? "这个分类下没有单独设置加价的商品按此加价，之后上架到这个分类的新商品也会自动套用；填 0 则沿用全店默认加价。百分比模式按售价比例，固定金额模式按每件增加金额。"
                                    : "没有单独设置加价、所在分类也没有加价规则的商品按此加价，之后主站上架的新商品也会自动套用。百分比示例：100 元填写 50 售价 150 元；固定金额示例：填写 10 每件加 10 元。",
                                "加价后价格出现小数时的处理方式，例如加价后 3.66 元：四舍五入 → 4 元、向上取整 → 4 元；加价后 3.20 元：四舍五入 → 3 元、向上取整 → 4 元。"
                            ),
                            {
                                title: "统一覆盖",
                                name: "override",
                                type: "switch",
                                text: "覆盖|保留",
                                default: 1,
                                tips: globalCategoryId
                                    ? "开启：清掉这个分类里各商品单独设置的加价，统一按这条规则。关闭：单独设置过的商品保持原样。"
                                    : "开启：清掉各商品与各分类单独设置的加价，全店统一按这条规则。关闭：单独设置过的商品和分类保持原样。"
                            }
                        ]
                    }
                ],
                assign: Object.assign({category_id: globalCategoryId, override: 1}, premiumAssign(rule)),
        renderComplete: unique => premiumPopupOpen(unique),
                autoPosition: true,
                height: "auto",
                width: "480px",
                done: () => {
                    _ItemTable.refresh();
                    _CateTable.refresh();
                }
            });

            if (globalCategoryId) {
                const row = ($('#master_category').bootstrapTable('getData') || []).find(item => Number(item.id) === Number(globalCategoryId));
                openPopup(row?.user_category || {});
                return;
            }
            util.post("/user/api/master/premiumRule", {}, res => openPopup(res.data || {}));
        });


        $('.unbind-subdomain').click(function () {
            message.ask("您正在解绑子域名，解绑后，用户将无法再通过旧子域名访问您的店铺。", () => {
                util.post("/user/api/business/unbind", {type: 0}, res => {
                    message.success("解绑成功");
                    setTimeout(() => {
                        window.location.reload()
                    }, 500);
                })
            });
        });

        $('.unbind-topdomain').click(function () {
            message.ask("您正在解绑独立域名，解绑后，用户将无法再通过独立域名访问您的店铺。", () => {
                util.post("/user/api/business/unbind", {type: 1}, res => {
                    message.success("解绑成功");
                    setTimeout(() => {
                        window.location.reload()
                    }, 500);
                })
            });
        });

    }


    function _NoticeEditor() {
        const $mount = $('.notice-editor');
        if (!$mount.length) return;
        ['basePath', 'workerPath', 'modePath', 'themePath'].forEach(name => {
            ace.config.set(name, '/assets/common/js/editor/code/lib');
        });
        $mount.html(EditorV2.buildHtml({name: 'notice', placeholder: i18n('填写店铺公告，支持 Markdown 语法')}));
        EditorV2.register($mount.get(0), {
            name: 'notice',
            uploadUrl: '/user/api/upload/send',
            height: 420,
            value: getVar('_business_notice_var') ?? ""
        });
    }


    function _CategoryDef() {
        _CateTable = new Table("/user/api/master/category", "#master_category");
        _CateTable.setTree(1);
        // 分类树要整棵渲染，接口不分页(#922)：分页会让父分类不在同一页的子分类直接消失
        _CateTable.disablePagination();
        _CateTable.setColumns([
            {field: 'icon', title: '#', type: "image"},
            {field: 'name', title: '主站分类名称'},
            {
                field: 'status',
                title: '状态',
                type: "button",
                buttons: [
                    {
                        icon: 'fa-duotone fa-regular fa-eye',
                        title: "显示",
                        show: item => !item.user_category || item.user_category.status == 1,
                        class: "text-success",
                        click: (event, value, row, index) => {
                            let values = row.user_category;

                            if (!values) {
                                values = {id: 0, category_id: row.id};
                            }

                            util.post("/user/api/master/setCategoryStatus", values, res => {
                                message.success("已生效");
                                _CateTable.refresh();
                            });
                        }
                    },
                    {
                        icon: 'fa-duotone fa-regular fa-eye-slash',
                        title: "隐藏",
                        show: item => item?.user_category && item?.user_category?.status == 0,
                        class: "text-danger",
                        click: (event, value, row, index) => {
                            let values = row.user_category;

                            if (!values) {
                                values = {id: 0, category_id: row.id};
                            }

                            util.post("/user/api/master/setCategoryStatus", values, res => {
                                message.success("已生效");
                                _CateTable.refresh();
                            });
                        }
                    },
                ]
            }
            , {
                field: 'user_name', title: '自定义名称', formatter: function (val, item) {
                    if (!item.user_category || !item.user_category.name) {
                        return '-';
                    }
                    return item?.user_category?.name;
                }
            },
            {
                field: 'premium', title: '分类加价', class: "normal", formatter: function (val, item) {
                    const rule = item.user_category;
                    if (!rule || !(premiumValue(rule) > 0)) {
                        return '-';
                    }
                    return format.badge(premiumLabel(rule), "a-badge-success");
                }
            },
            {
                field: 'operation',
                title: '',
                type: "button",
                buttons: [
                    {
                        icon: 'fa-duotone fa-regular fa-eye',
                        title: "查看商品",
                        class: "text-success",
                        click: (event, value, row) => showCommodities(row)
                    },
                    {
                        icon: 'fa-duotone fa-regular fa-gear',
                        title: "设置",
                        class: "text-primary",
                        click: (event, value, row, index) => {
                            let values = row.user_category;

                            if (!values) {
                                values = {category_id: row.id};
                            }

                            component.popup({
                                submit: '/user/api/master/setCategory',
                                tab: [
                                    {
                                        name: `${util.icon("fa-duotone fa-regular fa-gear")} ${i18n(row.name)}`,
                                        form: [
                                            {title: "cid", name: "category_id", type: "input", hide: true},
                                            {
                                                title: "自定义名称",
                                                name: "name",
                                                type: "textarea",
                                                height: 48,
                                                placeholder: "自定义分类名称，不填写代表使用主站的，支持各种HTML美化代码"
                                            },
                                            ...premiumForm(
                                                "premium",
                                                "0 = 沿用全店默认加价",
                                                "这个分类下没有单独设置加价的商品按此加价，之后上架到这个分类的新商品也会自动套用。百分比模式按售价比例，固定金额模式按每件增加金额。",
                                                "加价后价格出现小数时的处理方式。"
                                            ),
                                            {title: "状态", name: "status", type: "switch", text: "显示|隐藏", default: 1} // 首次设置还没有记录，默认显示，否则保存即隐藏(#922)
                                        ]
                                    }
                                ],
                                assign: Object.assign({}, values, premiumAssign(values)),
                                renderComplete: unique => premiumPopupOpen(unique),
                                autoPosition: true,
                                height: "auto",
                                width: "480px",
                                done: () => {
                                    _CateTable.refresh();
                                    _ItemTable.refresh();
                                }
                            });
                        }
                    },

                ]
            }
        ]);
        _CateTable.render();
    }


    function _ItemDef() {
        _ItemTable = new Table("/user/api/master/commodity", "#master_commodity");
        _ItemTable.setPagination(50, [10, 20, 50, 100]);
        _ItemTable.setColumns([
            {field: 'cover', title: '#', type: "image"},
            {field: 'name', title: '商品名称'}
            , {field: 'user_price', title: '当前等级拿货价', class: "normal"}
            , {field: 'price', title: '游客价', class: "normal"}
            , {
                field: 'status',
                title: '状态',
                class: "normal",
                type: "button",
                buttons: [
                    {
                        icon: 'fa-duotone fa-regular fa-eye',
                        title: "显示",
                        show: item => !item.user_commodity || item.user_commodity.status == 1,
                        class: "text-success",
                        click: (event, value, row, index) => {
                            let values = row.user_commodity;

                            if (!values) {
                                values = {id: 0, commodity_id: row.id};
                            }

                            util.post("/user/api/master/setCommodityStatus", values, res => {
                                message.success("已生效");
                                _ItemTable.refresh();
                            });
                        }
                    },
                    {
                        icon: 'fa-duotone fa-regular fa-eye-slash',
                        title: "隐藏",
                        show: item => item?.user_commodity && item?.user_commodity?.status == 0,
                        class: "text-danger",
                        click: (event, value, row, index) => {
                            let values = row.user_commodity;

                            if (!values) {
                                values = {id: 0, commodity_id: row.id};
                            }

                            util.post("/user/api/master/setCommodityStatus", values, res => {
                                message.success("已生效");
                                _ItemTable.refresh();
                            });
                        }
                    },
                ]
            }
            , {
                field: 'user_name', title: '自定义名称', formatter: function (val, item) {
                    if (!item.user_commodity || !item.user_commodity.name) {
                        return '-';
                    }
                    return item?.user_commodity?.name;
                }
            }
            , {
                field: 'premium', title: '加价规则', class: "normal", formatter: function (val, item) {
                    const rule = item.premium_rule;
                    if (!rule) {
                        return '-';
                    }
                    const label = premiumLabel(rule);
                    if (rule.source === 'category') {
                        return format.badge(`${label} · ${i18n('分类规则')}`, "a-badge-info");
                    }
                    if (rule.source === 'shop') {
                        return format.badge(`${label} · ${i18n('全店默认')}`, "a-badge-info");
                    }
                    return format.badge(label, "a-badge-success");
                }
            },
            {
                field: 'marked_price', title: '加价后价格', class: "normal", formatter: (value, item) => {
                    if (value == null) return '—';
                    const amount = format.currencySymbol() + format.amount(value);
                    const price = item.price_from ? i18n('{price}起').replace('{price}', amount) : amount;
                    return $('<strong class="commodity-price">').text(price).prop('outerHTML');
                }
            },
            {
                field: 'operation',
                title: '',
                type: "button",
                buttons: [
                    {
                        icon: 'fa-duotone fa-regular fa-gear',
                        title: "设置",
                        class: "text-primary",
                        click: (event, value, row, index) => {
                            let values = row?.user_commodity;

                            if (!values) {
                                values = {commodity_id: row.id};
                            }

                            component.popup({
                                submit: '/user/api/master/setCommodity',
                                tab: [
                                    {
                                        name: `${util.icon("fa-duotone fa-regular fa-gear")} ${i18n(row.name)}`,
                                        form: [
                                            {title: "cid", name: "commodity_id", type: "input", hide: true},
                                            {
                                                title: "自定义名称",
                                                name: "name",
                                                type: "textarea",
                                                height: 48,
                                                placeholder: "自定义商品名称，不填写代表使用主站的，支持HTML美化代码"
                                            },
                                            {
                                                title: "自定义商品介绍",
                                                name: "description",
                                                type: "textarea",
                                                height: 160,
                                                placeholder: "不填写代表使用主站的商品介绍，支持HTML",
                                                tips: "主站的介绍里可能带有主站自己的广告或联系方式，可以在这里改成你自己的。留空则继续沿用主站介绍。"
                                            },
                                            ...premiumForm(
                                                "premium",
                                                "0 = 按分类规则或全店默认加价",
                                                "单独给这件商品设置加价，优先于分类规则和全店默认加价。百分比示例：100 元填写 50 售价 150 元；固定金额示例：填写 10 每件加 10 元。",
                                                "加价后价格出现小数时的处理方式。仅对设置了加价的商品生效。"
                                            ),
                                            {title: "状态", name: "status", type: "switch", text: "显示|隐藏", default: 1} // 首次设置还没有记录，默认显示，否则保存即隐藏(#922)
                                        ]
                                    }
                                ],
                                assign: Object.assign({}, values, premiumAssign(values)),
                                renderComplete: unique => premiumPopupOpen(unique),
                                autoPosition: true,
                                height: "auto",
                                width: "480px",
                                done: () => {
                                    _ItemTable.refresh();
                                }
                            });
                        }
                    },

                ]
            }
        ]);
        _ItemTable.render();
    }


    _OpenBusinessGroup();
    _NoticeEditor();

    // 进入商品设置时读取最新上架清单，不复用在其他标签页停留期间的旧数据。
    const $tab = $('.uc-tab[data-tab="commodity"]');
    function loadCatalog() {
        if (!_ItemTable) {
            _CategoryDef();
            _ItemDef();
            return;
        }
        _CateTable.refresh(false);
        showCommodities();
    }
    $tab.on('click', loadCatalog);
    if ((!$tab.length || $tab.hasClass('active')) && $('#master_commodity').length) loadCatalog();
}();
