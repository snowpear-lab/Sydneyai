"""Offline Smarty and browser checks for the upgrade listing and read-only details."""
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
$render = static function (array $row) use ($smarty) {
    $row = \App\Service\MapleUpgrade::storefrontDetail($row);
    $data = \App\Util\ViewSafe::escape(['item'=>\App\Util\CommodityLang::detail($row)]);
    $smarty->assign('item', $data['item']);
    return $smarty->fetch(template('Item'));
};
$closed = $render($item);
$legacy = $render(['cover'=>'/favicon.ico', 'description'=>'请填写 authSessionJson。ignored-private-description',
    'widget'=>[['name'=>'authSessionJson', 'type'=>'textarea']]] + $item);
$smarty->assign('item', ['maple_upgrade'=>false] + $item);
$normal = $smarty->fetch(template('Item'));
$smarty->assign('category', [['id'=>1, 'name'=>'ChatGPT', 'commodity_count'=>2, 'icon'=>'/favicon.ico']]);
$smarty->assign('categoryId', 1);
$smarty->assign('config', ['notice'=>'']);
$listing = $smarty->fetch(template('Index'));
echo json_encode([$closed, $legacy, $normal, $listing], JSON_THROW_ON_ERROR);
"""
    with tempfile.TemporaryDirectory() as tmp:
        result = subprocess.run([os.environ.get('PHP_BINARY', 'php')], input=source.encode(), cwd=root,
                                env={**os.environ, "MAPLE_COMPILE": tmp}, capture_output=True)
        if result.returncode:
            raise RuntimeError((result.stdout + result.stderr).decode(errors="replace")[:500])
        body, legacy, normal, listing = json.loads(result.stdout)
        for public in (body, legacy):
            assert "fixture-item-variable" not in public and "<script" not in public
            assert "ignored-private-description" not in public and "authSessionJson" not in public
        assert "fixture-item-variable" in normal and "/assets/user/controller/index/item.js" in normal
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
    return listing, head + body + cached, head + legacy + cached


def check(page, width, templates):
    listing, html, legacy = templates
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
                dict(id=13, name="普通月卡", cover="/favicon.ico", stock_state=1, price="45.00", delivery_way=0)
            ]})
        if url.path == "/user/api/index/stock":
            stock.append(parse_qs(req.post_data)["item_id"][0])
            return route.fulfill(json={"code": 200, "data": {"stock_state": 2 if len(stock) == 2 else 0}})
        if url.path == "/upgrade.png":
            if os.environ.get("MAPLE_TEST_COVER"):
                return route.fulfill(path=os.environ["MAPLE_TEST_COVER"])
            return route.fulfill(content_type="image/svg+xml", body='<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360"/>')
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
    page.goto("https://local.test/")
    upgrade = page.locator('.item-card-cell[data-id="12"]')
    normal = page.locator('.item-card-cell[data-id="13"]')
    expect(upgrade).to_have_attribute("href", "/item/12")
    expect(upgrade).to_contain_text("暂未开放")
    expect(normal.locator(".soldout-ribbon")).to_have_text("售罄")
    expect(normal).to_contain_text("自动发货")
    expect(normal).to_contain_text("45.00")
    for state in ["库存充足", "售罄"]:
        page.clock.fast_forward(31000)
        expect(normal.locator(".stock-status")).to_have_text(state)
        assert normal.get_attribute("href") == ("/item/13" if state == "库存充足" else "javascript:void(0);")
        expect(upgrade).to_have_attribute("href", "/item/12")
        assert not upgrade.locator(".soldout, .stock-status, .soldout-ribbon, .price").count()
        assert all(label not in upgrade.inner_text() for label in ("售罄", "发货", "0.00", "库存"))
    assert stock == ["13"] * 3, stock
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
    assert not errors and not posted and stock == ["13"] * 3, (errors, posted, stock)
    print(f"{width}px: stock refresh, listing, cover, introduction, legacy fallback and closed checkout passed")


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
