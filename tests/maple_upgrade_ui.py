"""Offline Smarty and browser checks for the buyer's upgrade checkout. No live accounts or payments."""
import json
import os
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import urlparse

from playwright.sync_api import sync_playwright, expect

root = Path(__file__).resolve().parents[1]
output = os.environ.get("MAPLE_TEST_OUTPUT")


def render():
    source = r"""<?php
require 'vendor/autoload.php';
function lang($x) { return $x; }
function item_var($item) { return 'fixture-item-variable'; }
function ready($url) { return 'fixture-script-'. $url; }
function t($x) { return $x; }
function contact_type_msg($type) { return '联系方式'; }
function widget_render($widget) { return ''; }
$item = ['id'=>12,'maple_upgrade'=>true,'name'=>'ChatGPT 会员升级','cover'=>'/favicon.ico',
    'invoice_supported'=>false, 'delivery_way'=>1, 'description'=>'ignored-private-description',
    'contact_type'=>0, 'trade_captcha'=>0, 'coupon'=>0,'config'=>[], 'seckill_status'=>0,
    'maximum'=>1, 'merchant_member_hint'=>'', 'draft_status'=>0, 'widget'=>[]];
$tpl = file_get_contents('app/View/User/Theme/Cartoon/Index/Item.html');
$tpl = preg_replace('/#\{include file="[^"]+"\}/', '', $tpl);
$smarty = new Smarty();
$smarty->left_delimiter = '#{';
$smarty->right_delimiter = '}';
$smarty->setCompileDir(getenv('MAPLE_COMPILE'));
$smarty->assign('user', null);
$smarty->assign('item', $item);
$closed = $smarty->fetch('string:'.$tpl);
$smarty->assign('item', ['maple_upgrade'=>false] + $item);
$normal = $smarty->fetch('string:'.$tpl);
echo json_encode([$closed, $item, $normal], JSON_THROW_ON_ERROR);
"""
    with tempfile.TemporaryDirectory() as tmp:
        result = subprocess.run([os.environ.get('PHP_BINARY', 'php')], input=source.encode(), cwd=root,
                                env={**os.environ, "MAPLE_COMPILE": tmp}, capture_output=True)
        if result.returncode:
            raise RuntimeError((result.stdout + result.stderr).decode(errors="replace")[:500])
        body, item, normal = json.loads(result.stdout)
        assert "fixture-item-variable" not in body and "fixture-script-" not in body
        assert "fixture-item-variable" in normal and "fixture-script-/assets/user/controller/index/item.js" in normal
        assert "<form" in normal and "item-checkout" in normal and "会员升级暂未开放" not in normal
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
    page.set_default_timeout(8000)
    page.on("pageerror", lambda exc: errors.append(str(exc)[:170]))

    def respond(route):
        req = route.request
        url = urlparse(req.url)
        if url.hostname != "local.test":
            return route.abort()
        if url.path == "/item/12":
            return route.fulfill(content_type="text/html; charset=utf-8", body=html)
        if url.path.startswith("/assets/") or url.path == "/favicon.ico":
            file = (root / url.path[1:]).resolve()
            return route.fulfill(path=str(file)) if file.is_file() and root in file.parents else route.abort()
        posted.append(url.path)
        return route.abort()

    page.route("**/*", respond)
    page.goto("https://local.test/item/12")
    expect(page.get_by_role("heading", name="会员升级暂未开放")).to_be_visible()
    assert not page.locator("form, textarea, input, .pay-list, .item-checkout__next").count()
    assert "ignored-private-description" not in page.locator("main").inner_text()
    link = page.get_by_role("link", name="返回商城")
    page.keyboard.press("Tab")
    expect(link).to_be_focused()
    assert link.get_attribute("href") == "/"
    assert link.evaluate("node => node.getBoundingClientRect().height >= 24")
    assert page.evaluate("document.documentElement.scrollWidth <= innerWidth + 1")
    assert not errors and not posted, (errors, posted)
    if output:
        Path(output).mkdir(exist_ok=True, parents=True)
        page.screenshot(path=str(Path(output) / f"buyer-closed-{width}.png"), full_page=True)
    print(f"{width}px: unavailable state, keyboard return, no credential or payment controls, no API calls passed")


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
