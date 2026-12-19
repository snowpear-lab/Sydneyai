"""Offline integration checks for the production admin scripts. Run with Playwright and Chrome."""
import json
import os
import re
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[1]
out = Path(os.environ["MAPLE_TEST_OUTPUT"]) if os.environ.get("MAPLE_TEST_OUTPUT") else None
header = (root / "app/View/Admin/Header.html").read_text("utf8")
footer = (root / "app/View/Admin/Footer.html").read_text("utf8")
view = (root / "app/View/Admin/Shared/Store.html").read_text("utf8")
body = re.sub(r"""#\{t\(["']([^"']+)["']\)\}""", r"\1", view)
body = re.sub(r"#\{[^}]+\}", "", body)
css = re.findall(r'"(/assets/[^"]+\.css)"', header.split("],")[0])
js = ["/assets/common/js/ready.js"] + re.findall(r'"(/assets/[^"]+\.js(?:\?[^"]+)?)"', footer.split("],")[0])
controllers = re.findall(r'#\{ready\("([^"]+)"\)\}', view)
html = (
    '<!doctype html><html lang="zh-cn" data-theme="light"><head><meta charset="utf-8">'
    '<meta name="viewport" content="width=device-width, initial-scale=1">'
    + "".join('<link rel="stylesheet" href="' + path + '">' for path in css)
    + '</head><body id="kt_body"><main id="pjax-container">' + body + '</main>'
    + '<script>document.documentElement.dataset.adminLayout=innerWidth<992?"mobile":"desktop";</script>'
    + "".join('<script src="' + path + '"></script>' for path in js)
    + "<script>setVar('MANAGE_OWNER', true);"
    + "".join('ready("' + path + '");' for path in controllers) + "</script></body></html>"
)
store = dict(id=1, name="MaplePass 卡台", type=7, domain="https://maple1189ai.com",
             app_id="maple_card", currency="USDT", currency_rate="7.25", balance=88.66)
product = dict(planId="plus-monthly", checkoutCountry="PH", unit_price_usdt="20.10",
               max_quantity=3, in_stock=True, title="测试套餐")
session = '{"accessToken":"fixture-sensitive"}'


def check_page(page, width):
    errors, posts, stores, unhandled = [], [], [], []
    page.on("pageerror", lambda error: errors.append(str(error)[:150]))
    poll = False

    def respond(route):
        nonlocal poll
        request = route.request
        url = urlparse(request.url)
        if url.hostname != "local.test":
            return route.abort()
        if url.path == "/admin/store/index":
            return route.fulfill(content_type="text/html; charset=utf-8", body=html)
        if url.path.startswith("/assets/"):
            asset = (root / url.path[1:]).resolve()
            if root in asset.parents and asset.is_file():
                return route.fulfill(path=str(asset))
        data = {}
        if url.path == "/admin/api/app/latest":
            data = {"local": "test", "latest": True}
        if url.path == "/admin/api/store/data":
            data = {"list": [store], "total": 1}
        if url.path == "/admin/api/store/save":
            stores.append(parse_qs(request.post_data, keep_blank_values=True))
            data = {"id": 1}
        if url.path == "/admin/api/store/maple":
            params = parse_qs(request.post_data)
            if set(params) != {"id", "action", "secret_payload"} or request.headers.get("x-requested-with") != "XMLHttpRequest":
                unhandled.append("Unexpected API parameters")
            action = params["action"][0]
            fields = json.loads(params["secret_payload"][0])
            posts.append((action, fields))
            data = {"message": "OK"}
            if action == "wallet":
                data = {"walletBalanceUsdt": "42.20", "message": '<img src=x onerror="alert(1)">'}
            if action == "catalog":
                data = {"products": [product]}
            if action == "createCdks":
                data = {"cdks": ["MPC-TEST-001", "MPC-TEST-002"]}
            if action == "cdks":
                data = {"cdks": [{"code": "MPC-TEST-003", "status": "UNUSED"}]}
            if action == "cardProducts":
                data = {"products": [{"productCode": "PTEST", "brand": "Visa", "minAmount": 20}]}
            if action == "transactions":
                return route.fulfill(json={"code": 0, "msg": "请核对虚拟卡编号"})
            if action == "ledger":
                data = {"entries": [{"kind": "CARD_OPEN", "amount": "3.15"}]}
            if action == "upgrade":
                data = {"job": {"id": "upg_1", "status": "queued"}}
                poll = True
            if action == "task":
                data = {"task": {"id": fields["taskId"], "status": "succeeded", "feeStatus": "CHARGED"}}
                poll = False
        return route.fulfill(json={"code": 200, "msg": "success", "data": data})

    def shot(name):
        if out:
            page.screenshot(path=str(out / f"{name}-{width}.png"))

    page.route("**/*", respond)
    page.set_default_timeout(4500)
    page.goto("https://local.test/admin/store/index", wait_until="load")
    page.wait_for_timeout(750)
    panel = page.locator(".maple-panel")
    select = panel.locator("select[name=operation]")

    def press(label):
        panel.get_by_role("button", name=label, exact=True).click()

    def field(name):
        return panel.locator(f'[name="{name}"]')

    def fill(params):
        for name, value in params.items():
            if isinstance(value, bool):
                field(name).set_checked(value)
            else:
                field(name).fill(str(value))

    def submit(action, confirm=True):
        count = len(posts)
        panel.locator(".mp-actions .mp-submit").click()
        if confirm:
            assert panel.locator(".mp-confirm").is_visible() and len(posts) == count
            panel.locator(".mp-accept").click()
        page.wait_for_function("() => !document.querySelector('.maple-panel [name=operation]').disabled")
        assert len(posts) == count + 1 and posts[-1][0] == action, (action, [p[0] for p in posts])
        if confirm:
            assert posts[-1][1]["confirm"] is True
        return posts[-1][1]

    def layout_check():
        report = panel.evaluate("""p => {
            const nodes = Array.from(p.querySelectorAll('button, input, select, textarea, label, dd, dt, p, summary'));
            const bounds = p.getBoundingClientRect();
            return nodes.filter(node => {
                const rect = node.getBoundingClientRect();
                return rect.width && (rect.left < bounds.left - 1 || rect.right > bounds.right + 1 ||
                    (node.matches('button, input, select, textarea') && (!node.labels?.length && !node.textContent.trim())));
            }).map(n => n.tagName + ' ' + n.className)
        }""")
        assert not report, report
        assert panel.evaluate("p=>p.scrollWidth<=p.clientWidth+1 && p.getBoundingClientRect().width <= innerWidth")

    def open_panel():
        if width < 992:
            page.locator("[data-admin-mobile-card-more]:visible").first.click()
            page.get_by_role("button", name="MaplePass 卡台", exact=True).last.click()
        else:
            page.locator("a.maple-open:visible").first.focus()
            page.keyboard.press("Enter")
        panel.wait_for(state="visible")
        assert select.evaluate("s => document.activeElement === s")
        assert not posts

    try:
        shot("table")
        open_panel()
        submit("wallet", False)
        assert not panel.locator(".mp-results img").count() and "42.20" in panel.inner_text()
        layout_check()
        shot("wallet")
        select.select_option("cardProducts")
        submit("cardProducts", False)
        press("使用此卡段开卡")
        assert field("productCode").input_value() == "PTEST"
        fill({"initialAmount": "20"})
        before = len(posts)
        panel.locator(".mp-actions .mp-submit").click()
        assert "20.00 USD" in panel.inner_text() and "0.50 USDT" in panel.inner_text()
        page.keyboard.press("Escape")
        assert len(posts) == before and not panel.locator(".mp-confirm").is_visible()
        opened = submit("open")
        assert opened["idempotencyKey"].startswith("syd_") and panel.locator(".mp-actions .mp-submit").is_disabled()
        press("新建一笔")
        assert field("idempotencyKey").input_value() != opened["idempotencyKey"]
        select.select_option("batchOpen")
        fill({"initialAmount": "35", "quantity": "21", "productCode": "PTEST"})
        panel.locator(".mp-actions .mp-submit").click()
        assert not panel.locator(".mp-confirm").is_visible()
        fill({"quantity": 2})
        assert submit("batchOpen")["quantity"] == "2"
        select.select_option("recharge")
        fill({"cardId": "123", "amountUsd": "20.15"})
        assert submit("recharge")["amountUsd"] == "20.15"
        select.select_option("transactions")
        fill({"cardId": "123"})
        submit("transactions", False)
        assert "核对" in panel.get_by_role("alert").inner_text()
        select.select_option("ledger")
        fill({"kind": "CARD_OPEN", "pageSize": 1, "startAt": "2026-01-10T13:40"})
        ledger = submit("ledger", False)
        assert ledger["startAt"].endswith("Z")
        press("下一页")
        page.wait_for_function("() => !document.querySelector('.maple-panel [name=operation]').disabled")
        assert posts[-1][1]["page"] == "2" and posts[-1][1]["startAt"] == ledger["startAt"]
        press("自助 CDK")
        submit("catalog", False)
        press("编辑套餐")
        assert field("in_stock").is_checked() and field("planId").input_value() == "plus-monthly"
        layout_check()
        shot("catalog")
        assert submit("configure")["in_stock"] is True
        select.select_option("createCdks")
        fill({"planId": product["planId"], "checkoutCountry": "PH", "quantity": 2})
        create = submit("createCdks")
        assert re.fullmatch(r"[0-9a-f]{32}", create["requestId"]) and "MPC-TEST-001" in panel.inner_text()
        select.select_option("cdks")
        submit("cdks", False)
        press("核对并作废")
        assert submit("voidCdk")["code"] == "MPC-TEST-003"
        press("直充与续费")
        submit("config", False)
        for action in ["accountCheck", "quote", "subscriptionCancel", "subscriptionRenew"]:
            select.select_option(action)
            fill({"authSessionJson": session})
            if action == "subscriptionRenew":
                field("paymentMode").select_option("card")
                fill({"number": "4242424242424242", "cvc": "123", "expYear": "2099", "expMonth": "08"})
            sent = submit(action)
            assert sent["authSessionJson"] == session and not field("authSessionJson").input_value()
            if action == "subscriptionRenew":
                assert sent["card"]["expMonth"] == "08" and not field("cvc").input_value()
        select.select_option("upgrade")
        field("paymentMode").select_option("original_card")
        assert field("cardId").count() == 0
        field("paymentMode").select_option("virtual")
        fill({"planId": product["planId"], "checkoutCountry": "PH", "authSessionJson": session,
              "autoOpenCard": True, "autoRechargeCard": True})
        layout_check()
        shot("upgrade")
        sent = submit("upgrade")
        assert sent["autoOpenCard"] and sent["autoRechargeCard"] and "card" not in sent
        assert poll and "upg_1" in panel.get_by_role("status").inner_text()
        if width == 1366:
            panel.get_by_text("已完成", exact=False).first.wait_for(timeout=8000)
            assert not poll and posts[-1] == ("task", {"taskId": "upg_1"})
        else:
            press("暂停刷新")
            press("查询进度")
            panel.get_by_text("已完成", exact=False).first.wait_for()
        press("获取官方账单")
        assert submit("invoice", False)["taskId"] == "upg_1"
        select.select_option("cancel")
        fill({"taskId": "upg_2"})
        submit("cancel")
        page.evaluate("document.documentElement.dataset.theme='dark'")
        press("自助 CDK")
        select.select_option("configure")
        layout_check()
        shot("dark")
        page.keyboard.press("Escape")
        assert not panel.count()
        assert not page.evaluate("""()=>[...Object.values(localStorage), ...Object.values(sessionStorage)].join().includes('fixture-sensitive')""")
        page.get_by_role("button", name="新增店铺").last.click()
        page.locator(".block-type .layui-select-title").last.click()
        page.locator('.block-type dd[lay-value="7"]').last.click()
        key = page.locator("input[name=app_key]").last
        assert key.get_attribute("type") == "password"
        assert page.locator("select[name=maple_mode]").last.input_value() == "maple_card"
        assert page.locator("[name=currency]").last.input_value() == "USDT"
        assert not page.locator(".block-domain").last.is_visible()
        key.fill("mp_live_" + "fixture")
        page.locator(".block-type .layui-select-title").last.click()
        page.locator('.block-type dd[lay-value="0"]').last.click()
        assert not key.input_value() and not page.locator(".block-maple_mode").last.is_visible()
        page.locator(".block-type .layui-select-title").last.click()
        page.locator('.block-type dd[lay-value="7"]').last.click()
        if width == 1366:
            page.locator(".block-maple_mode .layui-select-title").last.click()
            page.locator('.block-maple_mode dd[lay-value="maple"]').last.click()
            page.locator("[name=currency_rate]").last.fill("7.25")
        key.fill("mp_live_" + "fixture")
        page.locator(".layui-layer-btn0").last.click()
        page.wait_for_timeout(500)
        mode = "maple" if width == 1366 else "maple_card"
        assert len(stores) == 1 and stores[0]["app_id"] == [mode] and "maple_mode" not in stores[0]
        assert stores[0]["currency"] == ["USDT"] and stores[0]["domain"] == [store["domain"]]
        assert not errors and not unhandled, (errors, unhandled)
        assert len(set(p[0] for p in posts)) == 21
        print(f"{width}px: {mode} save, all 19 endpoints + 2 catalog operations, confirmations, polling, redaction and layout passed")
    except Exception:
        shot("failed")
        print("UI check failed", width, errors, unhandled, [p[0] for p in posts])
        print(page.locator("body").inner_text()[:280])
        raise


if __name__ == "__main__":
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel="chrome", headless=True,
            args=["--disable-background-networking", "--disable-component-update"])
        for size in [(1366, 900), (390, 844), (320, 690)]:
            context = browser.new_context(viewport={"width": size[0], "height": size[1]},
                is_mobile=size[0] < 600, has_touch=size[0] < 600, reduced_motion="reduce", service_workers="block")
            check_page(context.new_page(), size[0])
            context.close()
        browser.close()
