"""Offline Smarty and browser checks for the buyer's upgrade checkout. No live accounts or payments."""
import json
import os
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import urlparse, parse_qs

from playwright.sync_api import sync_playwright, expect

root = Path(__file__).resolve().parents[1]
output = os.environ.get("MAPLE_TEST_OUTPUT")


def render():
    source = r"""<?php
require 'vendor/autoload.php';
function lang($x) { return $x; }
function t($x) { return $x; }
function contact_type_msg($type) { return '联系方式'; }
function widget_render($widget) { return ''; }
$item = ['id'=>12,'maple_upgrade'=>true,'name'=>'ChatGPT 会员升级','cover'=>'/favicon.ico',
    'invoice_supported'=>false, 'delivery_way'=>1, 'description'=>'确认报价后付款，升级结果可在订单中查看。',
    'contact_type'=>0, 'trade_captcha'=>0, 'coupon'=>0,'config'=>[], 'seckill_status'=>0,
    'maximum'=>1, 'merchant_member_hint'=>'', 'draft_status'=>0, 'widget'=>[]];
$tpl = file_get_contents('app/View/User/Theme/Cartoon/Index/Item.html');
$tpl = substr($tpl, strpos($tpl, '<style'), strpos($tpl, '#{ready(') - strpos($tpl, '<style'));
$smarty = new Smarty();
$smarty->left_delimiter = '#{';
$smarty->right_delimiter = '}';
$smarty->setCompileDir(getenv('MAPLE_COMPILE'));
$smarty->assign('user', null);
$smarty->assign('item', $item);
echo json_encode([$smarty->fetch('string:'.$tpl), $item], JSON_THROW_ON_ERROR);
"""
    with tempfile.TemporaryDirectory() as tmp:
        result = subprocess.run([os.environ.get('PHP_BINARY', 'php')], input=source.encode(), cwd=root,
                                env={**os.environ, "MAPLE_COMPILE": tmp}, capture_output=True)
        if result.returncode:
            raise RuntimeError((result.stdout + result.stderr).decode(errors="replace")[:500])
        body, item = json.loads(result.stdout)
    css = ["/assets/common/css/bootstrap.min.css", "/assets/common/css/_.css", "/assets/user/css/_glass.css",
           "/assets/common/fonts/material-icons.css", "/assets/user/css/index.css"]
    scripts = ["/assets/common/js/jquery.min.js", "/assets/common/js/util.js", "/assets/common/js/format.js"]
    return ('<!doctype html><html lang="zh-CN" data-theme="light"><head><meta charset="utf-8">'
            '<meta name="viewport" content="width=device-width, initial-scale=1">'
            + "".join('<link rel="stylesheet" href="' + url + '">' for url in css)
            + "</head><body>" + body
            + "".join('<script src="' + url + '"></script>' for url in scripts)
            + "<script>const fixture = " + json.dumps(item) + """; const getVar=k=>k==='_var_item'?fixture:null;
            const i18n=x=>x; const message={error:x=>document.body.dataset.error=x};
            util.post = (url,data,done,fail) => {
                if (typeof url==='object') ({url,data,done,fail} = url);
                fetch(url,{method:'POST',body:new URLSearchParams(data)}).then(r=>r.json()).then(r=>r.code===200?done(r):fail(r));
            };
            </script><script src="/assets/user/controller/index/item.js"></script></body></html>""")


def check(page, width, html):
    errors, posted = [], []
    state = "checking"
    page.set_default_timeout(8000)
    page.on("pageerror", lambda exc: errors.append(str(exc)[:170]))

    def respond(route):
        nonlocal state
        req = route.request
        url = urlparse(req.url)
        if url.hostname != 'local.test':
            return route.abort()
        if url.path == '/item/12':
            return route.fulfill(content_type='text/html; charset=utf-8', body=html)
        if url.path.startswith('/assets/') or url.path == '/favicon.ico':
            file = (root / url.path[1:]).resolve()
            return route.fulfill(path=str(file)) if file.is_file() and root in file.parents else route.abort()
        params = parse_qs(req.post_data or "")
        posted.append((url.path, params))
        if url.path == '/user/api/index/pay':
            data = [dict(id=1, name='余额支付', handle='#system', cost=0),
                    dict(id=2, name='在线支付', handle='fixture', cost=0.025, cost_type=1)]
        elif url.path == '/user/api/maple/upgradeQuote':
            assert req.headers['x-requested-with'] == 'XMLHttpRequest'
            data = dict(token='fixture-quote', remaining=200)
            if "secret_payload" in params:
                assert set(params) == {'item_id', 'authorized', 'secret_payload'}
                if params['secret_payload'] == ['invalid']:
                    return route.fulfill(json=dict(code=0, msg='无法识别账单地区'))
                state = data['status'] = 'checking'
            elif 'targetPlan' in params:
                assert params['targetPlan'] == ['pro5x']
                state = data['status'] = 'quoting'
            elif state == 'checking':
                data.update(status='select', country='PH', source='plus', targets=['pro5x', 'pro20x'])
            else:
                data.update(status='ready', amount='89.04', currency='CNY', country='PH', source='plus', target='pro5x')
        elif url.path == '/user/api/order/trade':
            return route.fulfill(json=dict(code=0, msg='已拦截模拟支付'))
        else:
            errors.append('Unexpected request ' + url.path)
            return route.abort()
        return route.fulfill(json=dict(code=200, data=data))

    def snap(kind):
        if output:
            Path(output).mkdir(exist_ok=True, parents=True)
            page.screenshot(path=str(Path(output) / f'buyer-{kind}-{width}.png'), full_page=True)

    page.route("**/*", respond)
    page.goto('https://local.test/item/12')
    assert not errors, errors
    get = page.locator
    check_account = get('#maple-check')
    next_step = get('.item-checkout__next')
    assert next_step.is_disabled()
    get('#maple-session').fill('invalid')
    check_account.click()
    expect(get('#maple-status')).to_contain_text('授权')
    assert not [row for row in posted if 'upgradeQuote' in row[0]]
    get('#maple-agree').check()
    check_account.click()
    expect(get('#maple-status')).to_contain_text('无法识别')
    assert next_step.is_disabled()
    get('#maple-session').fill('private-fixture')
    check_account.click()
    expect(get('#maple-account')).to_contain_text('菲律宾')
    assert get('#maple-session').input_value() == '' and get('#maple-target option').count() == 2
    assert next_step.is_disabled()
    get('#maple-price').click()
    expect(next_step).to_be_enabled()
    expect(get('.abacus .price')).to_contain_text('89.04')
    get('#maple-target').select_option('pro20x')
    assert next_step.is_disabled() and '89.04' not in get('.abacus .price').inner_text()
    get('#maple-target').select_option('pro5x')
    get('#maple-price').click()
    expect(next_step).to_be_enabled()
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
    snap("price")
    get('[name=contact]').fill('fixture@example.invalid')
    get('[name=password]').fill('fixture-only')
    next_step.click()
    expect(get('.item-checkout__sku')).to_contain_text('PH')
    expect(get('.item-checkout__price')).to_contain_text('89.04')
    pay = get('.pay[data-id="2"]')
    expect(pay).to_contain_text('91.26')
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
    snap('confirm')
    pay.click()
    page.wait_for_function("document.body.dataset.error === '已拦截模拟支付'")
    trades = [p for path, p in posted if path.endswith('order/trade')]
    assert len(trades) == 1 and trades[0]['maple_confirmed'] == ['1'] and trades[0]['num'] == ['1']
    assert trades[0]['maple_payable'] == ['91.26'] and trades[0]['maple_expected'] == ['89.04']
    assert trades[0]['maple_target'] == ['pro5x'] and trades[0]['maple_country'] == ['PH']
    assert all('private-fixture' not in str(p) for path, p in posted if 'secret_payload' not in p)
    assert not page.evaluate("[...Object.values(localStorage),...Object.values(sessionStorage),document.body.innerText].join().includes('private-fixture')")
    get('.item-checkout__back').click()
    get('#maple-agree').uncheck()
    assert next_step.is_disabled() and get('#maple-target').is_hidden()
    assert not errors, errors
    print(f'{width}px: consent, account check, polling, quote changes, payment total, private fields and layout passed')


if __name__ == "__main__":
    template = render()
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel='chrome', args=['--disable-background-networking', '--disable-component-update'])
        for width, height in [(1366, 900), (390, 844), (320, 690)]:
            context = browser.new_context(viewport=dict(width=width, height=height), is_mobile=width < 600,
                                          has_touch=width < 600, service_workers='block', reduced_motion='reduce')
            check(context.new_page(), width, template)
            context.close()
        browser.close()
