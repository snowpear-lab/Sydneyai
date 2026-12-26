"""Offline Smarty and browser checks for storefront pricing, closed upgrades and the upgrade checkout."""
import json
import os
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from playwright.sync_api import sync_playwright, expect

root = Path(__file__).resolve().parents[1]
output = os.environ.get("MAPLE_TEST_OUTPUT")


def render():
    source = r"""<?php
define('BASE_PATH', getenv('MAPLE_COMPILE'));
require 'vendor/autoload.php';
\Kernel\Util\Lang::reset('zh-cn');
function lang($x) { return $x; }
function item_var($item) { return 'fixture-item-variable'; }
function ready($url) { return '<script src="'.htmlspecialchars($url, ENT_QUOTES).'"></script>'; }
function t($x) { return $x; }
function contact_type_msg($type) { return '联系方式'; }
function widget_render($widget) { return ''; }
$item = ['id'=>12,'maple_upgrade'=>true,'name'=>'ChatGPT 会员升级','cover'=>'/upgrade.png',
    'invoice_supported'=>false, 'delivery_way'=>1, 'description'=>'<p>已有 ChatGPT 订阅，可以在原账号上补差升级。</p>'
        .'<h3>可选套餐与费用</h3><p>能升到哪一档，取决于账号当前的订阅和升级资格。</p>'
        .'<h3>30 天订阅质保</h3><p>若升级后的订阅在质保期内提前失效，请凭订单号联系本店客服。</p>'
        .'<p>请勿向他人提供账号密码、验证码、登录会话或访问令牌。</p>',
    'contact_type'=>0, 'trade_captcha'=>0, 'coupon'=>0,'config'=>[], 'seckill_status'=>0,
    'maximum'=>1, 'merchant_member_hint'=>'', 'draft_status'=>0, 'widget'=>[]];
function template($name) {
    $html = file_get_contents("app/View/User/Theme/Cartoon/Index/$name.html");
    return 'string:'.preg_replace('/#\{include file="[^"]+"\}/', '', $html);
}
$smarty = new Smarty();
$smarty->left_delimiter = '#{';
$smarty->right_delimiter = '}';
$smarty->setCompileDir(getenv('MAPLE_COMPILE'));
$smarty->assign('user', null);
$render = static function (array $row, bool $open = false) use ($smarty) {
    $row = \App\Service\MapleUpgrade::storefrontDetail($row, $open);
    $data = \App\Util\ViewSafe::escape(['item'=>\App\Util\CommodityLang::detail($row)]);
    $smarty->assign('item', $data['item']);
    return $smarty->fetch(template('Item'));
};
$closed = $render($item);
$legacy = $render(['cover'=>'/favicon.ico', 'description'=>'请填写 authSessionJson。ignored-private-description',
    'widget'=>[['name'=>'authSessionJson', 'type'=>'textarea']]] + $item);
$opened = $render(['trade_captcha'=>1, 'upgrade_targets'=>implode(',', \App\Service\MapleUpgradePricing::targetPlans('AUTO'))] + $item, true);
$smarty->assign('config', ['currency_symbol'=>'¥']);
$smarty->assign('item', ['id'=>13, 'name'=>'普通月卡', 'maple_upgrade'=>false, 'maximum'=>0,
    'merchant_member_hint'=>'代理价5件起', 'config'=>['category'=>['标准'=>80, '加量'=>130]]] + $item);
$normal = $smarty->fetch(template('Item'));
$smarty->assign('category', [['id'=>1, 'name'=>'ChatGPT', 'commodity_count'=>2, 'icon'=>'/favicon.ico']]);
$smarty->assign('categoryId', 1);
$smarty->assign('config', ['notice'=>'']);
$listing = $smarty->fetch(template('Index'));
echo json_encode([$closed, $legacy, $normal, $listing, $opened], JSON_THROW_ON_ERROR);
"""
    with tempfile.TemporaryDirectory() as tmp:
        result = subprocess.run([os.environ.get('PHP_BINARY', 'php')], input=source.encode(), cwd=root,
                                env={**os.environ, "MAPLE_COMPILE": tmp}, capture_output=True)
        if result.returncode:
            raise RuntimeError((result.stdout + result.stderr).decode(errors="replace")[:500])
        body, legacy, normal, listing, opened = json.loads(result.stdout)
        for public in (body, legacy):
            assert "fixture-item-variable" not in public and "<script" not in public
            assert "ignored-private-description" not in public and "authSessionJson" not in public
        assert "fixture-item-variable" in normal and "/assets/user/controller/index/item.js" in normal
        assert "fixture-item-variable" not in opened and "/assets/user/controller/index/upgrade.js" in opened
        assert "/assets/user/controller/index/item.js" not in opened and "暂未开放" not in opened
        assert "<form" in normal and "item-checkout" in normal and "暂未开放" not in normal
    css = ["/assets/common/css/bootstrap.min.css", "/assets/common/css/_.css", "/assets/user/css/_glass.css",
           "/assets/common/fonts/material-icons.css", "/assets/user/css/index.css"]
    scripts = ["/assets/common/js/jquery.min.js", "/assets/common/js/util.js", "/assets/common/js/format.js"]
    head = ('<!doctype html><html lang="zh-CN" data-theme="light"><head><meta charset="utf-8">'
            '<meta name="viewport" content="width=device-width, initial-scale=1">'
            + "".join('<link rel="stylesheet" href="' + url + '">' for url in css)
            + '</head><body class="uc-body">')
    deps = "".join('<script src="' + url + '"></script>' for url in scripts)
    listing = head + deps + """
        <script>const getVar=k=>k==='CAT_ID'?1:null, i18n=x=>x, Loading={show(){},hide(){}};</script>
        <script src="/assets/user/js/trade.js"></script>""" + listing + "</body></html>"
    # Simulate a cached copy of the checkout script loading on a closed item.
    cached = (deps + """<script>const getVar=k=>k==='_var_item'?{maple_upgrade:true}:null;
            const i18n=x=>x; const message={error:x=>document.body.dataset.error=x};
            util.post = (url,data,done,fail) => {
                if (typeof url==='object') ({url,data,done,fail} = url);
                fetch(url,{method:'POST',body:new URLSearchParams(data)}).then(r=>r.json()).then(r=>r.code===200?done(r):fail(r));
            };
            </script><script src="/assets/user/controller/index/item.js"></script></body></html>""")
    # Resolve quotes manually so an older request can finish after a more recent selection.
    ordinary = head + deps + """
        <script>
        const getVar=k=>k==='_var_item'?{id:13, maximum:0, config:{category:{标准:80, 加量:130}}}:null;
        const i18n=x=>x, quotes=[];
        util.post = opt => {
            if (opt.url.endsWith('/valuation')) quotes.push(opt);
            else if (opt.url.endsWith('/stock')) opt.done({data:{stock_state:2}});
            else if (opt.url.includes('/pay?')) opt.done({data:[]});
            else throw new Error('unexpected request');
        };
        </script>""" + normal + "</body></html>"
    opened = head + deps + """
        <script>
        const getVar=()=>null, i18n=x=>x, message={error:x=>document.body.dataset.error=x}, Loading={show(){},hide(){}};
        </script>""" + opened + "</body></html>"
    return listing, head + body + cached, head + legacy + cached, ordinary, opened


def check(page, width, templates):
    listing, html, legacy, ordinary, _ = templates
    errors, posted, stock = [], [], []
    page.set_default_timeout(8000)
    page.on("pageerror", lambda exc: errors.append(str(exc)[:170]))

    def respond(route):
        req = route.request
        url = urlparse(req.url)
        if url.hostname != "local.test":
            posted.append("unexpected external request")
            return route.abort()
        if url.path == "/":
            return route.fulfill(content_type="text/html; charset=utf-8", body=listing)
        if url.path == "/user/api/index/commodity":
            assert parse_qs(url.query) == {"categoryId": ["1"]}
            return route.fulfill(json={"code": 200, "data": [
                dict(id=12, name="ChatGPT 会员升级", maple_upgrade=True, cover="/upgrade.png",
                     stock_state=0, price="0.00", delivery_way=1, recommend=1),
                dict(id=13, name="普通月卡", cover="/favicon.ico", stock_state=1, price="80.00", delivery_way=0,
                     bulk_price=dict(quantity=5, unit_price="65.00", total="325.00", **{"from": True})),
                dict(id=14, name="美区月卡", cover="/favicon.ico", stock_state=2, price="320.00", delivery_way=1,
                     bulk_price=dict(quantity=5, unit_price="270.00", total="1350.00")),
                dict(id=15, name="限购一件", cover="/favicon.ico", stock_state=2, price="45.00", delivery_way=1)
            ]})
        if url.path == "/user/api/index/stock":
            stock.append(parse_qs(req.post_data)["item_id"][0])
            state = 2 if stock[-1] != "13" or stock.count("13") == 2 else 0
            return route.fulfill(json={"code": 200, "data": {"stock_state": state}})
        if url.path == "/upgrade.png":
            if os.environ.get("MAPLE_TEST_COVER"):
                return route.fulfill(path=os.environ["MAPLE_TEST_COVER"])
            return route.fulfill(content_type="image/svg+xml", body='<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360"/>')
        if url.path == "/item/13":
            return route.fulfill(content_type="text/html; charset=utf-8", body=ordinary)
        if url.path == "/item/11":
            return route.fulfill(content_type="text/html; charset=utf-8", body=legacy)
        if url.path == "/item/12":
            return route.fulfill(content_type="text/html; charset=utf-8", body=html)
        if url.path.startswith("/assets/") or url.path == "/favicon.ico":
            file = (root / url.path[1:]).resolve()
            return route.fulfill(path=str(file)) if file.is_file() and root in file.parents else route.abort()
        posted.append(url.path)
        return route.abort()

    page.route("**/*", respond)
    page.clock.install()
    if width == 390:
        page.add_init_script("""document.addEventListener('DOMContentLoaded', () => {
            document.documentElement.dataset.theme = 'dark';
            document.body.style.background = '#151a21';
        })""")
    page.goto("https://local.test/")
    upgrade = page.locator('.item-card-cell[data-id="12"]')
    normal = page.locator('.item-card-cell[data-id="13"]')
    expect(upgrade).to_have_attribute("href", "/item/12")
    expect(upgrade).to_contain_text("暂未开放")
    expect(normal.locator(".soldout-ribbon")).to_have_text("售罄")
    expect(normal).to_contain_text("自动发货")
    expect(normal).to_contain_text("80.00")
    expect(normal.locator(".bulk-price")).to_contain_text("满5件批发价")
    expect(normal.locator(".bulk-price strong")).to_have_text("¥65/件起")
    expect(page.locator('[data-id="14"] .bulk-price strong')).to_have_text("¥270/件")
    assert not page.locator('[data-id="15"] .bulk-price, .item-card-upgrade .bulk-price').count()
    assert page.locator(".bulk-price").evaluate_all(
        "rows => rows.length === 2 && rows.every(row => row.scrollWidth <= row.clientWidth + 1)")
    for state in ["库存充足", "售罄"]:
        page.clock.fast_forward(31000)
        expect(normal.locator(".stock-status")).to_have_text(state)
        assert normal.get_attribute("href") == ("/item/13" if state == "库存充足" else "javascript:void(0);")
        expect(upgrade).to_have_attribute("href", "/item/12")
        assert not upgrade.locator(".soldout, .stock-status, .soldout-ribbon, .price").count()
        assert all(label not in upgrade.inner_text() for label in ("售罄", "发货", "0.00", "库存"))
    assert stock.count("13") == 3 and "12" not in stock, stock
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
    if output:
        Path(output).mkdir(exist_ok=True, parents=True)
        page.screenshot(path=str(Path(output) / f"buyer-list-{width}.png"), full_page=True)
    if width < 600:
        upgrade.tap()
    else:
        page.locator(".switch-category").focus()
        page.keyboard.press("Tab")
        expect(upgrade).to_be_focused()
        assert upgrade.evaluate("node => getComputedStyle(node).outlineStyle !== 'none'")
        page.keyboard.press("Enter")
    page.wait_for_url("https://local.test/item/12")
    expect(page.get_by_role("heading", name="ChatGPT 会员升级")).to_be_visible()
    expect(page.get_by_text("暂未开放", exact=True)).to_be_visible()
    expect(page.locator(".item-cover")).to_have_attribute("src", "/upgrade.png")
    assert page.locator(".item-cover").evaluate("img => img.complete && img.naturalWidth > 0")
    expect(page.get_by_role("heading", name="30 天订阅质保")).to_be_visible()
    expect(page.locator("main")).to_contain_text("可以在原账号上补差升级")
    assert not page.locator("form, textarea, input, .pay-list, .item-checkout__next").count()
    assert "ignored-private-description" not in page.locator("main").inner_text()
    link = page.get_by_role("link", name="返回商城")
    page.keyboard.press("Tab")
    expect(link).to_be_focused()
    assert link.get_attribute("href") == "/"
    assert link.evaluate("node => getComputedStyle(node).outlineStyle !== 'none'")
    assert link.evaluate("node => node.getBoundingClientRect().height >= 24")
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
    assert not errors and not posted, (errors, posted)
    if output:
        Path(output).mkdir(exist_ok=True, parents=True)
        page.screenshot(path=str(Path(output) / f"buyer-closed-{width}.png"), full_page=True)
    page.goto("https://local.test/item/11")
    expect(page.get_by_text("暂未开放", exact=True)).to_be_visible()
    expect(page.locator("main")).to_contain_text("请勿向他人提供账号登录信息")
    assert not page.locator(".item-cover, form, textarea, input, .pay-list, .item-checkout__next").count()
    assert "ignored-private-description" not in page.locator("main").inner_text()
    assert not errors and not posted and stock.count("13") == 3 and "12" not in stock, (errors, posted, stock)

    page.goto("https://local.test/item/13")
    bulk = page.locator(".item-buy .bulk-price")
    price = page.locator(".abacus .price")
    expect(bulk).to_be_hidden()

    def quote(index, amount, unit, total):
        page.evaluate("""([i, price, unit_price, total]) => quotes[i].done({data:{
            price, bulk_price: {quantity:5, unit_price, total}
        }})""", [index, amount, unit, total])

    assert page.evaluate("quotes.length === 1 && quotes[0].data.race === '标准'")
    quote(0, "80.00", "65.00", "325.00")
    expect(price).to_have_text("¥80")
    expect(bulk).to_contain_text("满5件批发价")
    expect(bulk).to_contain_text("¥65/件")
    expect(bulk).to_contain_text("5件合计 ¥325")
    page.locator(".switch-race").nth(1).click()
    expect(bulk).to_be_hidden()
    assert page.evaluate("quotes[1].data.race === '加量'")
    quote(1, "130.00", "105.62", "528.10")
    expect(bulk).to_contain_text("¥105.62/件")
    expect(bulk).to_contain_text("5件合计 ¥528.1")
    page.locator(".switch-race").first.click()
    page.locator(".switch-race").nth(1).click()
    quote(3, "130.00", "105.62", "528.10")
    quote(2, "80.00", "65.00", "325.00")
    expect(bulk).to_contain_text("¥105.62/件")
    expect(price).to_have_text("¥130")
    assert bulk.evaluate("row => row.scrollWidth <= row.clientWidth + 1")
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
    if output:
        page.locator(".item-buy").screenshot(path=str(Path(output) / f"buyer-price-{width}.png"))
    page.locator("input[name=num]").fill("5")
    page.locator("input[name=num]").blur()
    assert page.evaluate("quotes.length === 5 && +quotes[4].data.num === 5")
    quote(4, "528.10", "105.62", "528.10")
    expect(price).to_have_text("¥528.1")
    expect(bulk).to_contain_text("¥105.62/件")
    page.locator(".change-num-sub").click()
    page.evaluate("quotes[5].done({data:{price:'520.00', bulk_price:null}})")
    expect(bulk).to_be_hidden()
    assert not errors and not posted, (errors, posted)
    print(f"{width}px: listing, stock refresh, closed checkout, bulk prices and variant changes passed")


def check_open(page, width, html):
    errors, quotes, trades, external = [], [], [], []
    session = '{"accessToken":"fixture-sensitive"}'
    steps = []
    page.set_default_timeout(8000)
    page.on("pageerror", lambda exc: errors.append(str(exc)[:170]))

    def respond(route):
        req = route.request
        url = urlparse(req.url)
        if url.hostname != "local.test":
            external.append(url.hostname)
            return route.abort()
        if url.path == "/item/12":
            return route.fulfill(content_type="text/html; charset=utf-8", body=html)
        if url.path.startswith("/assets/") or url.path == "/favicon.ico":
            file = (root / url.path[1:]).resolve()
            return route.fulfill(path=str(file)) if file.is_file() and root in file.parents else route.abort()
        if url.path in ("/upgrade.png", "/user/captcha/image"):
            return route.fulfill(content_type="image/svg+xml", body='<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360"/>')
        if url.path == "/user/api/index/pay":
            return route.fulfill(json={"code": 200, "data": [
                dict(id=1, name="余额支付", icon="/favicon.ico", handle="#system", cost=0, cost_type=0),
                dict(id=2, name="支付宝", icon="/favicon.ico", handle="Alipay", cost=0.025, cost_type=1),
                dict(id=3, name="小额通道", icon="/favicon.ico", handle="Small", cost=0, cost_type=0, max_amount=50)]})
        if url.path == "/user/index/query":
            return route.fulfill(content_type="text/html", body="<p>order page</p>")
        params = {k: v[0] for k, v in parse_qs(req.post_data or "", keep_blank_values=True).items()}
        if url.path == "/user/api/maple/upgradeQuote":
            assert req.headers["x-requested-with"] == "XMLHttpRequest" and params["item_id"] == "12"
            quotes.append(params)
            return route.fulfill(json=steps.pop(0))
        if url.path == "/user/api/order/trade":
            trades.append(params)
            if len(trades) == 1:
                return route.fulfill(json={"code": 0, "msg": "验证码错误"})
            return route.fulfill(json={"code": 200, "data": {"url": "/user/index/query?tradeNo=99", "tradeNo": "99", "delivery_pending": True}})
        external.append(url.path)
        return route.abort()

    def answer(**data):
        return {"code": 200, "data": dict(token="t1", remaining=600) | data}

    select = answer(status="select", targets=["pro5x", "pro20x"], country="PH", source="plus")
    ready = answer(status="ready", target="pro5x", country="PH", source="plus", amount="81.62", currency="CNY", remaining=300)
    pro20 = answer(status="ready", target="pro20x", country="PH", source="plus", amount="900.00", currency="CNY", remaining=300)

    def fits():
        assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
        issues = page.locator(".upgrade-form").evaluate("""form => [...form.querySelectorAll('input,select,textarea,button')]
            .filter(n => n.getClientRects().length).filter(n => {
                const r = n.getBoundingClientRect();
                return r.left < 0 || r.right > innerWidth + 1 || (!n.labels?.length && !n.textContent.trim());
            }).map(n => n.id || n.className)""")
        assert not issues, issues

    def shot(name):
        if output:
            Path(output).mkdir(exist_ok=True, parents=True)
            page.screenshot(path=str(Path(output) / f"upgrade-{name}-{width}.png"), full_page=True)

    def detect(result=ready):
        steps.extend([answer(status="checking"), select, answer(status="quoting"), result])
        page.locator("#upgrade-session").fill(session)
        page.locator("#upgrade-agree").check()
        page.locator("#upgrade-check").click()
        expect(page.locator("#upgrade-status")).to_contain_text("正在检测")
        page.clock.fast_forward(2600)
        expect(page.locator("#upgrade-plan")).to_be_visible()
        # The detected region is quoted without another click.
        expect(page.locator("#upgrade-status")).to_contain_text("正在查询")
        page.clock.fast_forward(2600)
        expect(page.locator("#upgrade-pay")).to_be_visible()

    def price():
        steps.extend([answer(status="quoting"), ready])
        page.locator("#upgrade-price").click()
        expect(page.locator("#upgrade-status")).to_contain_text("正在查询")
        page.clock.fast_forward(2600)
        expect(page.locator("#upgrade-pay")).to_be_visible()

    page.route("**/*", respond)
    page.clock.install()
    if width == 390:
        page.add_init_script("""document.addEventListener('DOMContentLoaded', () => {
            document.documentElement.dataset.theme = 'dark';
            document.body.style.background = '#151a21';
        })""")
    page.goto("https://local.test/item/12")
    expect(page.locator("#upgrade-risk")).to_contain_text("登录凭证")
    target = page.locator("#upgrade-target")
    expect(target).to_be_visible()
    assert target.bounding_box()["y"] < page.locator("#upgrade-session").bounding_box()["y"]
    assert page.locator("#upgrade-pay").is_hidden() and page.locator("#upgrade-price").is_hidden()
    assert not page.locator("#upgrade-resume, #upgrade-continue, #upgrade-order").count()
    assert target.locator("option").all_text_contents() == ["自动匹配可升级套餐", "Plus", "Pro 5x", "Pro 20x", "Pro Max"]
    fits()
    shot("start")
    # Nothing is sent before the buyer supplies a session and agrees.
    page.locator("#upgrade-check").click()
    expect(page.locator("#upgrade-status")).to_contain_text("请先填写")
    page.locator("#upgrade-session").fill(session)
    page.locator("#upgrade-check").click()
    expect(page.locator("#upgrade-status")).to_contain_text("本人授权")
    assert not quotes
    detect()
    assert quotes[0]["secret_payload"] == session and quotes[0]["authorized"] == "1"
    assert page.locator("#upgrade-session").input_value() == "" and "菲律宾 (PH)" in page.locator("#upgrade-account").inner_text()
    assert all("secret_payload" not in q for q in quotes[1:]) and quotes[2]["targetPlan"] == "pro5x"
    pay = page.locator(".pay-list .pay")
    expect(page.locator("#upgrade-total")).to_have_text("Plus → Pro 5x · ¥81.62")
    expect(pay.nth(0)).to_contain_text("实付 ¥81.62")
    expect(pay.nth(1)).to_contain_text("实付 ¥83.66")
    expect(pay.nth(2)).to_be_disabled()
    fits()
    shot("pay")
    expect(page.locator("#upgrade-pay")).to_contain_text("付款成功后系统会自动提交升级")
    pay.nth(1).click()
    assert not trades
    page.locator("#upgrade-contact").fill("buyer@example.invalid")
    page.locator("#upgrade-password").fill("fixture-pass")
    page.locator("#upgrade-captcha").fill("12")
    # Changing the target or letting a quote expire removes the payment step.
    steps.append(pro20)
    page.locator("#upgrade-target").select_option("pro20x")
    expect(page.locator("#upgrade-total")).to_have_text("Plus → Pro 20x · ¥900")
    assert quotes[-1]["targetPlan"] == "pro20x"
    # Exercise the styled native picker. Cancelling a keyboard change must keep the current quote.
    if page.evaluate("CSS.supports('appearance: base-select')"):
        before = len(quotes)
        if width < 600:
            target.tap()
        else:
            target.click()
        expect(page.locator("#upgrade-target:open")).to_be_visible()
        assert target.evaluate("""s => getComputedStyle(s).appearance === 'base-select' &&
            [...s.options].every(o => {
                const r = o.getBoundingClientRect();
                return r.height >= 40 && r.left >= 0 && r.right <= innerWidth;
            })""")
        shot("picker")
        page.keyboard.press("ArrowUp")
        page.keyboard.press("Escape")
        expect(target).to_be_focused()
        expect(target).to_have_value("pro20x")
        expect(page.locator("#upgrade-pay")).to_be_visible()
        assert len(quotes) == before
    steps.append({"code": 0, "msg": "查询过于频繁"})
    page.locator("#upgrade-target").select_option("pro5x")
    expect(page.locator("#upgrade-status")).to_contain_text("查询过于频繁")
    expect(page.locator("#upgrade-pay")).to_be_hidden()
    price()
    page.clock.fast_forward(301000)
    expect(page.locator("#upgrade-status")).to_contain_text("报价已过期")
    expect(page.locator("#upgrade-pay")).to_be_hidden()
    price()
    pay.nth(1).click()
    page.wait_for_function("document.body.dataset.error === '验证码错误'")
    # Explicit choices must survive entering the account and confirming consent.
    page.locator("#upgrade-agree").uncheck()
    expect(page.locator("#upgrade-pay")).to_be_hidden()
    before = len(quotes)
    target.select_option("pro20x")
    page.locator("#upgrade-session").fill(session)
    page.locator("#upgrade-agree").check()
    assert len(quotes) == before
    steps.extend([select, pro20])
    page.locator("#upgrade-check").click()
    expect(page.locator("#upgrade-total")).to_have_text("Plus → Pro 20x · ¥900")
    assert len(quotes) == before + 2 and quotes[-1]["targetPlan"] == "pro20x"
    assert target.input_value() == "pro20x" and len(trades) == 1
    # A target unavailable on this account must not fall back to the first plan.
    page.locator("#upgrade-session").fill(session)
    target.select_option("plus")
    before = len(quotes)
    steps.append(select)
    page.locator("#upgrade-check").click()
    expect(page.locator("#upgrade-status")).to_contain_text("请重新选择")
    expect(target).to_be_focused()
    assert target.input_value() == "" and len(quotes) == before + 1
    expect(page.locator("#upgrade-pay")).to_be_hidden()
    expect(page.locator("#upgrade-price")).to_be_hidden()
    steps.append(ready)
    target.select_option("pro5x")
    expect(page.locator("#upgrade-pay")).to_be_visible()
    assert quotes[-1]["targetPlan"] == "pro5x"
    # An account without a subscription is sent to the Plus card. A new check removes the link.
    offer = page.locator("#upgrade-offer")
    expect(offer).to_be_hidden()
    steps.append({"code": 200, "data": {"status": "unsubscribed", "message": "该账号没有生效中的订阅",
                                         "offer": {"url": "/item/93", "name": "ChatGPT Plus 月卡 · 自助兑换"}}})
    page.locator("#upgrade-session").fill(session)
    page.locator("#upgrade-check").click()
    expect(offer).to_have_text("去购买 ChatGPT Plus 月卡 · 自助兑换")
    expect(page.locator("#upgrade-status")).to_contain_text("没有生效中的订阅")
    assert offer.get_attribute("href") == "/item/93" and page.locator("#upgrade-session").input_value() == ""
    fits()
    shot("offer")
    steps.append({"code": 0, "msg": "卡台查询失败，请确认账号会话有效后重新检测"})
    page.locator("#upgrade-session").fill(session)
    page.locator("#upgrade-check").click()
    expect(page.locator("#upgrade-status")).to_contain_text("卡台查询失败")
    expect(offer).to_be_hidden()
    target.select_option("pro20x")
    detect(pro20)
    expect(pay.nth(1)).to_contain_text("实付 ¥922.5")
    pay.nth(1).evaluate("b => {b.click(); b.click()}")
    page.wait_for_url("**/user/index/query?tradeNo=99")
    assert len(trades) == 2 and trades[0]["maple_payable"] == "83.66" and trades[0]["maple_expected"] == "81.62"
    assert trades[1]["maple_payable"] == "922.50" and trades[1]["maple_expected"] == "900.00"
    assert trades[1]["pay_id"] == "2" and trades[1]["num"] == "1" and trades[1]["contact"] == "buyer@example.invalid"
    assert [t["maple_target"] for t in trades] == ["pro5x", "pro20x"]
    assert not any("fixture-sensitive" in value for t in trades for value in t.values())
    assert not page.evaluate("[...Object.values(localStorage), ...Object.values(sessionStorage)].join().includes('fixture-sensitive')")
    assert not errors and not external, (errors, external)
    print(f"{width}px: plan selection, eligibility, quote, expiry and direct checkout passed")


if __name__ == "__main__":
    template = render()
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel='chrome', args=['--disable-background-networking', '--disable-component-update'])
        for width, height in [(1366, 900), (390, 844), (320, 690)]:
            context = browser.new_context(viewport=dict(width=width, height=height), is_mobile=width < 600,
                                          has_touch=width < 600, service_workers='block', reduced_motion='reduce')
            check(context.new_page(), width, template)
            check_open(context.new_page(), width, template[-1])
            context.close()
        browser.close()
