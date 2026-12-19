!function () {
    const namespace = '.mdSharedPriceTemplateController';
    let table, controllerActive = true;
    let groupRevision = 0;

    if (typeof window.__mdPriceTemplateDestroy === 'function') window.__mdPriceTemplateDestroy();

    const escapeHtml = value => String(value ?? '').replace(/[&<>"']/g, c => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[c]);

    //商品名常带 <b>/<span> 等美化标签，预览里只要纯文本，
    //否则会把标签本身当内容显示出来
    const plainText = value => {
        const holder = document.createElement('div');
        holder.innerHTML = String(value ?? '');
        return (holder.textContent || '').trim();
    };

    const BASE = [
        {id: 0, name: '成本价'},
        {id: 1, name: '当前售价'}
    ];
    const TYPE = [
        {id: 1, name: '百分比 (%)'},
        {id: 0, name: '固定金额 (元)'}
    ];
    const ROUNDING = [
        {id: 0, name: '不取整（保留小数）'},
        {id: 1, name: '四舍五入到整元'},
        {id: 2, name: '向上取整到整元'}
    ];

    const typeName = value => (TYPE.find(t => t.id === Number(value)) || {}).name || '-';
    const ruleText = (type, value) => {
        const number = Number(value || 0);
        const amount = Math.abs(number);
        const label = number < 0 ? '原加价' : '优惠';
        return Number(type) === 1 ? `${i18n(label)} ${amount}%` : `${i18n(label)} ${amount.toFixed(2)} 元`;
    };

    /**
     * 模板编辑弹窗。会员等级规则用一张表编辑，值留空＝该等级不参与模板（保留商品原有配置）。
     */
    const modal = (title, assign = {}) => {
        component.popup({
            submit: '/admin/api/priceTemplate/save',
            tab: [
                {
                    name: title,
                    form: [
                        {title: 'id', name: 'id', type: 'input', hide: true},
                        {title: 'pricing_mode', name: 'pricing_mode', type: 'input', hide: true, default: 'discount'},
                        {title: 'level_config', name: 'level_config', type: 'textarea', hide: true},
                        {
                            title: '模板名称',
                            name: 'name',
                            type: 'input',
                            required: true,
                            placeholder: '例如：商品标准优惠'
                        },
                        {
                            title: '优惠基准',
                            name: 'base',
                            type: 'radio',
                            dict: BASE,
                            default: 0,
                            tips: '成本价＝商品的进货价；当前售价＝商品现在的游客价。对接商品需在共享店铺开启「成本价基准用账号拿货价」才按拿货价计算优惠。'
                        },
                        {
                            title: '游客价优惠方式',
                            name: 'guest_type',
                            type: 'radio',
                            dict: TYPE,
                            default: 1
                        },
                        {
                            title: '游客价优惠值',
                            name: 'guest_value',
                            type: 'input',
                            inputmode: 'decimal',
                            default: '0',
                            tips: '百分比填 30 表示减价 30%；固定金额填 3 表示减价 3 元。旧加价规则显示为负数，保存前请改为非负优惠值。'
                        },
                        {
                            title: '会员价优惠方式',
                            name: 'user_type',
                            type: 'radio',
                            dict: TYPE,
                            default: 1
                        },
                        {
                            title: '会员价优惠值',
                            name: 'user_value',
                            type: 'input',
                            inputmode: 'decimal',
                            default: '0',
                            tips: '设置原会员价的优惠；商户代理价已单独设置时，以对应代理价格为准。'
                        },
                        {
                            title: '价格取整',
                            name: 'rounding',
                            type: 'select',
                            dict: ROUNDING,
                            default: 0,
                            tips: '优惠后可统一取整到整元。'
                        },
                        {
                            title: false,
                            name: 'level_rules',
                            type: 'custom',
                            submit: false,
                            complete: (form, dom) => {
                                const revision = ++groupRevision;
                                dom.html(`<div class="mcy-card"><div class="text-gray-600 fs-7 mb-3">${i18n('会员等级优惠：留空表示该等级不参与本模板，应用时保留商品原有的等级价。旧加价显示为负数，保存前请改为非负优惠值。')}</div><table id="tpl-group-table"></table></div>`);

                                util.get('/admin/api/group/data', res => {
                                    if (!controllerActive || form.isDestroyed || revision !== groupRevision) return;

                                    let config = {};
                                    try {
                                        const raw = form.getData('level_config');
                                        config = JSON.parse(raw ? decodeURIComponent(raw) : '{}') || {};
                                    } catch (e) {
                                        config = {};
                                    }

                                    const list = (res.list || []).map(item => {
                                        const rule = config[item.id] || {};
                                        return Object.assign({}, item, {
                                            rule_type: rule.type ?? 1,
                                            rule_value: rule.value ?? ''
                                        });
                                    });

                                    const sync = () => form.setTextarea('level_config', JSON.stringify(config));
                                    const groupTable = new Table(list, dom.find('#tpl-group-table'));

                                    groupTable.setColumns([
                                        {
                                            field: 'name', title: '会员等级', class: 'nowrap',
                                            formatter: (_, row) => format.group(row)
                                        },
                                        {
                                            field: 'rule_type', title: '优惠方式', type: 'select', dict: TYPE,
                                            change: (value, row) => {
                                                config[row.id] = config[row.id] || {};
                                                config[row.id].type = Number(value);
                                                if (config[row.id].value === undefined || config[row.id].value === '') delete config[row.id];
                                                sync();
                                            }
                                        },
                                        {
                                            field: 'rule_value', title: '优惠值', type: 'input',
                                            //表格组件会把空值渲染成 "-"，这里还原成空白：本列留空＝该等级不参与模板
                                            formatter: value => (value === '-' ? '' : value),
                                            change: (value, row) => {
                                                if (value === '' || value === null) {
                                                    delete config[row.id];
                                                    sync();
                                                    return;
                                                }
                                                if (!Number.isFinite(Number(value)) || Number(value) < 0 || (Number(config[row.id]?.type ?? row.rule_type ?? 1) === 1 && Number(value) > 100)) {
                                                    layer.msg(i18n('优惠值须为非负数字，百分比不能超过100'));
                                                    return;
                                                }
                                                config[row.id] = config[row.id] || {};
                                                config[row.id].type = Number(config[row.id].type ?? row.rule_type ?? 1);
                                                config[row.id].value = Number(value);
                                                sync();
                                            }
                                        }
                                    ]);
                                    groupTable.render();
                                });
                            }
                        }
                    ]
                }
            ],
            assign: assign,
            autoPosition: true,
            height: 'auto',
            width: '720px',
            done: () => {
                if (!controllerActive || !table) return;
                table.refresh();
            }
        });
    };

    /**
     * 应用弹窗：选范围 -> 预览命中数量与前几条价格变化 -> 确认执行。
     */
    const applyModal = row => {
        const selectedProducts = new Set();
        component.popup({
            tab: [
                {
                    name: `${util.icon('fa-duotone fa-regular fa-wand-magic-sparkles')} ${i18n('应用模板')}：${escapeHtml(row.name)}`,
                    form: [
                        {title: 'template_id', name: 'template_id', type: 'input', hide: true},
                        {
                            title: '应用范围',
                            name: 'scope',
                            type: 'radio',
                            dict: [
                                {id: 'bound', name: `${i18n('仅绑定此模板')}（${Number(row.bound_count || 0)}）`},
                                {id: 'shared', name: '全部对接商品'},
                                {id: 'category', name: '指定分类'},
                                {id: 'selected', name: '指定商品'},
                                {id: 'all', name: '全部自营商品'}
                            ],
                            default: 'bound',
                            tips: '绑定：商品的加价模式选了这个模板',
                            change: (form, value) => {
                                value === 'category' ? form.show('category_ids') : form.hide('category_ids');
                                value === 'selected' ? form.show('product_picker') : form.hide('product_picker');
                            }
                        },
                        {
                            title: '商品分类',
                            name: 'category_ids',
                            type: 'checkbox',
                            dict: 'category->owner=0,id,name',
                            hide: true,
                            tips: '可选择多个分类，仅包含所选分类下的商品。'
                        },
                        {
                            title: '选择商品',
                            name: 'product_picker',
                            type: 'custom',
                            submit: false,
                            hide: true,
                            complete: (form, dom) => {
                                dom.html(`<div class="text-muted mb-2">${i18n('可搜索并跨页选择主站商品')} · <span class="tpl-selected-count"></span></div><table class="tpl-products"></table>`);
                                const $productTable = dom.find('.tpl-products');
                                const updateCount = () => dom.find('.tpl-selected-count').text(`${i18n('已选择')} ${selectedProducts.size} ${i18n('件商品')}`);
                                $productTable.on('check.bs.table uncheck.bs.table check-all.bs.table uncheck-all.bs.table', (event, value, previous) => {
                                    const changed = event.type === 'uncheck-all' ? previous : value;
                                    const rows = Array.isArray(changed) ? changed : [changed];
                                    rows.filter(Boolean).forEach(product => {
                                        const id = Number(product.id);
                                        if (id > 0) {
                                            event.type.startsWith('uncheck') ? selectedProducts.delete(id) : selectedProducts.add(id);
                                        }
                                    });
                                    updateCount();
                                });
                                $productTable.on('load-success.bs.table', () => {
                                    if (selectedProducts.size) $productTable.bootstrapTable('checkBy', {field: 'id', values: Array.from(selectedProducts)});
                                    updateCount();
                                });
                                const products = new Table('/admin/api/commodity/data', $productTable);
                                products.setWhere('display_scope', 1);
                                products.setPagination(10, [10, 20, 50]);
                                products.setColumns([
                                    {checkbox: true},
                                    {field: 'id', title: 'ID'},
                                    {field: 'name', title: '商品名称', formatter: value => escapeHtml(plainText(value))},
                                    {field: 'category_path', title: '分类', formatter: value => escapeHtml(Array.isArray(value) && value.length ? value.map(plainText).join(' / ') : '—')}
                                ]);
                                products.setSearch([{title: '商品名称', name: 'search-name', type: 'input'}]);
                                products.render();
                                updateCount();
                            }
                        }
                    ]
                }
            ],
            assign: {template_id: row.id, scope: 'bound'},
            autoPosition: true,
            //分类下拉展开时会超出弹层高度，默认的 overflow 会把它裁掉，这里放它出去
            content: {
                css: {
                    height: 'auto',
                    overflow: 'inherit'
                }
            },
            height: 'auto',
            width: '600px',
            confirmText: i18n('预览影响'),
            submit: (data, index) => {
                if (data.scope === 'category' && (!Array.isArray(data.category_ids) || data.category_ids.length === 0)) {
                    message.error(i18n('请选择商品分类'));
                    return false;
                }
                if (data.scope === 'selected') {
                    data.list = Array.from(selectedProducts);
                    if (!data.list.length) {
                        message.error(i18n('请选择要应用的商品'));
                        return false;
                    }
                }
                util.post('/admin/api/priceTemplate/applyImpact', data, res => {
                    if (!controllerActive) return;
                    const impact = res.data || {};
                    const total = Number(impact.total || 0);
                    const affected = Number(impact.affected ?? total);
                    const skipped = Number(impact.skipped || 0);
                    if (total === 0) {
                        message.alert(i18n(data.scope === 'bound' ? '还没有商品绑定这个模板，可以在商品管理的批量设置里切换' : '当前范围内没有可应用的商品'), 'warning');
                        return;
                    }
                    if (affected === 0) {
                        message.alert(`${i18n('命中')} ${total} ${i18n('个商品，但它们的')}${escapeHtml(impact.base_label || '')}${i18n('都是 0，已全部跳过。请先补齐')}${escapeHtml(impact.base_label || '')}${i18n('，或改用其他优惠基准。')}`, 'warning');
                        return;
                    }
                    if (impact.exceeded) {
                        message.alert(`${i18n('命中')} ${total} ${i18n('个商品，超过单次上限')} ${Number(impact.limit)} ${i18n('个，请缩小范围后分批应用')}`, 'warning');
                        return;
                    }

    const cell = 'padding:7px 12px;border-bottom:1px solid rgba(var(--md-on-surface-rgb,60,64,67),.08);';
                    const rows = (impact.preview || []).map(item => {
                        //种类价的变化直接列出来（前几个），纯种类商品的单价不变，光看单价会以为模板没生效
                        const changes = Array.isArray(item.category_changes) ? item.category_changes : [];
                        //已按成本价加过的种类价再套不会变：不变的只写价格不画箭头，全都不变时标出来
                        const catList = changes.map(c => c.old === c.new
                            ? `${escapeHtml(plainText(c.name))} ${escapeHtml(c.new)}`
                            : `${escapeHtml(plainText(c.name))} ${escapeHtml(c.old)}→<b style="color:#1a73e8;">${escapeHtml(c.new)}</b>`).join(' · ');
                        const catMore = Number(item.category_count || 0) > changes.length ? ` …${i18n('共')} ${Number(item.category_count)} ${i18n('个种类价')}` : '';
                        const catSame = Number(item.category_changed || 0) === 0 ? i18n('种类价不变：') : '';
                        const catTip = changes.length > 0
                            ? `<div style="font-size:11px;color:#9aa0a6;margin-top:2px;white-space:normal;">${catSame}${catList}${catMore}</div>`
                            : (Number(item.category_count || 0) > 0
                                ? `<div style="font-size:11px;color:#9aa0a6;margin-top:2px;">${i18n('含')} ${Number(item.category_count)} ${i18n('个种类价，随配置参数一起调整')}</div>`
                                : '');
                        //种类商品（含对接来的：上游对种类商品固定发成本价 0，拿货价按种类放在配置参数里）：
                        //下单按所选种类收费，单价不参与，基准列留空、单价不高亮，免得把没变的单价看成「新价格」
                        const byCategory = item.base_source === 'category';
                        const sourceTip = byCategory
                            ? `<div style="font-size:11px;color:#9aa0a6;margin-top:2px;white-space:normal;">${i18n('种类商品按所选种类计价，单价不参与优惠')}</div>`
                            : '';
                        const newCell = byCategory ? `${cell}text-align:right;color:#9aa0a6;` : `${cell}text-align:right;font-weight:700;color:#1a73e8;`;
                        return `<tr>
                        <td style="${cell}">${escapeHtml(plainText(item.name))}${catTip}${sourceTip}</td>
                        <td style="${cell}text-align:right;">${byCategory ? '—' : escapeHtml(item.base)}</td>
                        <td style="${cell}text-align:right;color:#9aa0a6;">${escapeHtml(item.old_price)}</td>
                        <td style="${newCell}">${escapeHtml(item.new_price)}</td>
                        <td style="${cell}text-align:right;color:#9aa0a6;">${escapeHtml(item.old_user_price)}</td>
                        <td style="${newCell}">${escapeHtml(item.new_user_price)}</td>
                    </tr>`;
                    }).join('');

                    const skipTip = skipped > 0
                        ? `<div class="mb-2 text-warning">${i18n('另有')} <b>${skipped}</b> ${i18n('个商品的')}${escapeHtml(impact.base_label || '')}${i18n('为 0，会被自动跳过（避免价格被算成 0）。')}</div>`
                        : '';
                    const detail = `<div style="text-align:left;">
                        <div class="mb-3">${i18n('本次将影响')} <b>${affected}</b> ${i18n('个商品，以下为前几条的价格变化预览：')}</div>
                        ${skipTip}
                        <div style="overflow-x:auto;"><table style="width:100%;font-size:13px;border-collapse:collapse;white-space:nowrap;">
                            <thead><tr style="color:#9aa0a6;font-size:12px;">
                                <th style="${cell}text-align:left;white-space:normal;">${i18n('商品')}</th>
                                <th style="${cell}text-align:right;">${i18n('基准')}</th>
                                <th style="${cell}text-align:right;">${i18n('原游客价')}</th>
                                <th style="${cell}text-align:right;">${i18n('新游客价')}</th>
                                <th style="${cell}text-align:right;">${i18n('原会员价')}</th>
                                <th style="${cell}text-align:right;">${i18n('新会员价')}</th>
                            </tr></thead>
                            <tbody>${rows}</tbody>
                        </table></div>
                        <div class="mt-3 text-danger">${i18n('价格将被直接覆盖，且没有一键撤销，请确认预览结果无误。')}</div>
                    </div>`;

                    message.ask(detail, () => {
                        util.post('/admin/api/priceTemplate/apply', data, done => {
                            if (!controllerActive) return;
                            message.success(done.msg || i18n('已应用'));
                            layer.close(index);
                        });
                    }, i18n('确认应用优惠模板？'), i18n('确认应用'), {
                        width: 'min(92vw, 860px)',
                        //style.bundle.css 给所有 Swal 的正文区写死了 max-height:200px，
                        //预览表格会被压成三四行；这里只对本弹窗放开
                        customClass: {htmlContainer: 'md-price-preview'}
                    });
                });
                return false; //预览与执行都在这里处理，不走组件默认提交
            }
        });
    };

    table = new Table('/admin/api/priceTemplate/data', '#price-template-table');
    table.setColumns([
        {checkbox: true},
        {field: 'name', title: '模板名称'},
        {
            field: 'base', title: '优惠基准', class: 'nowrap',
            formatter: value => format.badge((BASE.find(b => b.id === Number(value)) || {name: '-'}).name, 'a-badge-primary')
        },
        {
            field: 'guest_value', title: '游客价', class: 'nowrap',
            formatter: (value, row) => format.badge(ruleText(row.guest_type, value), 'a-badge-success')
        },
        {
            field: 'user_value', title: '会员价', class: 'nowrap',
            formatter: (value, row) => format.badge(ruleText(row.user_type, value), 'a-badge-info')
        },
        {
            field: 'level_config', title: '会员等级', class: 'nowrap',
            formatter: value => {
                let count = 0;
                try {
                    count = Object.keys(JSON.parse(value || '{}') || {}).length;
                } catch (e) {
                    count = 0;
                }
                return count > 0 ? format.badge(`${count} ${i18n('个等级')}`, 'a-badge-warning') : '-';
            }
        },
        {
            field: 'rounding', title: '取整', class: 'nowrap',
            formatter: value => (ROUNDING.find(r => r.id === Number(value)) || {name: '-'}).name
        },
        {
            field: 'bound_count', title: '绑定商品', class: 'nowrap',
            formatter: value => Number(value) > 0 ? format.badge(`${Number(value)} ${i18n('个商品')}`, 'a-badge-primary') : '-'
        },
        {field: 'create_time', title: '创建时间', class: 'nowrap'},
        {
            field: 'operation', title: '操作', class: 'nowrap', type: 'button', buttons: [
                {
                    icon: 'fa-duotone fa-regular fa-wand-magic-sparkles',
                    class: 'text-success',
                    title: '应用',
                    click: (event, value, row) => applyModal(row)
                },
                {
                    icon: 'fa-duotone fa-regular fa-pen-to-square',
                    class: 'text-primary',
                    title: '编辑',
                    click: (event, value, row) => {
                        modal(util.icon('fa-duotone fa-regular fa-pen-to-square') + ' ' + i18n('编辑优惠模板'), row);
                    }
                }
            ]
        }
    ]);
    table.setSearch([{title: '模板名称', name: 'search-name', type: 'input'}]);
    table.render();

    $('.btn-tpl-create').off(namespace).on('click' + namespace, () => {
        modal(util.icon('fa-duotone fa-regular fa-circle-plus') + ' ' + i18n('新建优惠模板'));
    });

    $('.btn-tpl-del').off(namespace).on('click' + namespace, () => {
        const data = table.getSelectionIds();
        if (data.length === 0) {
            layer.msg(i18n('请至少勾选 1 个模板'));
            return;
        }
        message.ask(i18n('删除模板不会影响已应用到商品上的价格，确认删除？'), () => {
            util.post('/admin/api/priceTemplate/del', {list: data}, res => {
                if (!controllerActive || !table) return;
                message.success(res.msg || i18n('删除成功'));
                table.refresh();
            });
        }, i18n('确认删除优惠模板？'), i18n('确认删除'));
    });

    function destroy() {
        if (!controllerActive) return;
        controllerActive = false;
        groupRevision += 1;
        $('.btn-tpl-create, .btn-tpl-del').off(namespace);
        $(document).off('pjax:beforeReplace' + namespace);
        if (table && !table.isDestroyed && typeof table.destroy === 'function') table.destroy();
        table = null;
        if (window.__mdPriceTemplateDestroy === destroy) delete window.__mdPriceTemplateDestroy;
    }

    window.__mdPriceTemplateDestroy = destroy;
    $(document).off('pjax:beforeReplace' + namespace).one('pjax:beforeReplace' + namespace, destroy);
}();
