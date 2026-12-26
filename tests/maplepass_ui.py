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


def render_view(filename):
    view = (root / "app/View/Admin/Shared" / filename).read_text("utf8")
    view = view.replace('#{include file="./MaplePanel.html"}', (root / "app/View/Admin/Shared/MaplePanel.html").read_text("utf8"))
    body = re.sub(r"""#\{t\(["']([^"']+)["']\)\}""", r"\1", view)
    body = re.sub(r"#\{[^}]+\}", "", body)
    css = re.findall(r'"(/assets/[^"]+\.css)"', header.split("],")[0])
    js = ["/assets/common/js/ready.js"] + re.findall(r'"(/assets/[^"]+\.js(?:\?[^"]+)?)"', footer.split("],")[0])
    controllers = re.findall(r'#\{ready\("([^"]+)"\)\}', view)
    return (
        '<!doctype html><html lang="zh-cn" data-theme="light"><head><meta charset="utf-8">'
        '<meta name="viewport" content="width=device-width, initial-scale=1">'
        + "".join('<link rel="stylesheet" href="' + path + '">' for path in css)
        + '</head><body id="kt_body"><main id="pjax-container">' + body + '</main>'
        + '<script>document.documentElement.dataset.adminLayout=innerWidth<992?"mobile":"desktop";</script>'
        + "".join('<script src="' + path + '"></script>' for path in js)
        + "<script>setVar('MANAGE_OWNER', true);"
        + "".join('ready("' + path + '");' for path in controllers) + "</script></body></html>"
    )


html = render_view("Store.html")
desk_html = render_view("Maple.html")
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


def check_desk(page, width):
    errors, posts = [], []
    account = 0 if width == 390 else 7
    state = "normal"
    page.on("pageerror", lambda error: errors.append(str(error)[:130]))
    plans = [
        dict(id="plus-monthly", name="ChatGPT Plus", direct=True,
             regions=[dict(name="菲律宾", code="PH", quote="982.14 PHP", estimate="112.16"),
                      dict(name="日本", code="JP", quote="3200 JPY", estimate=None),
                      dict(name="美区", code="US", product=dict(id=11, price="199.00", listed=False))]),
        dict(id="pro5x-monthly", name="ChatGPT Pro 5x", direct=True,
             regions=[dict(name="日本", code="JP", configured=dict(name="Pro", cost="200.00", enabled=True, maximum=2))]),
        dict(id="pro20x-direct-monthly", name="ChatGPT 直付 Pro 20x", direct=True, regions=[dict(name="瑞典", code="SE")]),
        dict(id="promax-monthly", name="ChatGPT Pro Max", direct=True, regions=[dict(name="美国", code="US")]),
        dict(id="go-monthly", name="ChatGPT Go", direct=True, regions=[dict(name="德国", code="DE")]),
        dict(id="subscription-upgrade", name="Plus / Pro 升级", direct=False, regions=[dict(name="菲律宾", code="PH")]),
        dict(id="credits", name="ChatGPT Credits", direct=False, regions=[]),
    ]
    upgrade_state = dict(id=13, mode="closed", trial=None, cardId="", verified=False)

    def respond(route):
        nonlocal account
        request = route.request
        url = urlparse(request.url)
        if url.hostname != "local.test":
            return route.abort()
        if url.path == "/admin/maple/index":
            return route.fulfill(content_type="text/html; charset=utf-8", body=desk_html)
        if url.path.startswith("/assets/"):
            asset = (root / url.path[1:]).resolve()
            if root in asset.parents and asset.is_file():
                return route.fulfill(path=str(asset))
        data = {}
        if url.path == "/admin/api/app/latest":
            data = {"local": "test", "latest": True}
        if url.path == "/admin/api/maple/desk":
            params = parse_qs(request.post_data)
            assert set(params) == {"action", "secret_payload"} and request.headers["x-requested-with"] == "XMLHttpRequest"
            action = params["action"][0]
            payload = json.loads(params["secret_payload"][0])
            posts.append((action, payload))
            if action == "connect":
                assert payload["confirm"] is True and payload["account"] == 0
                if payload["api_key"] == "mp_live_bad":
                    return route.fulfill(json={"code": 0, "msg": "请核对密钥后重试"})
                account = 7
            if action in ["status", "connect"]:
                data = dict(account=account, currency="CNY")
            if action == "plans":
                assert payload == {"account": 7}
                if state == "error":
                    return route.fulfill(json={"code": 0, "msg": "读取错误，请刷新套餐"})
                data = dict(plans=[] if state == "empty" else plans, currency="CNY", upgradeWallet=state != "wholesale",
                            categories=[] if state == "no_category" else [dict(id=2, name="平台 / AI 订阅")])
            if action == "publish":
                assert payload["confirm"] and payload["account"] == 7 and payload["category"] == 2
                if state == "unavailable":
                    return route.fulfill(json={"code": 0, "msg": "地区暂不可用，请重新选择"})
                data = dict(id=12, price="150.55", listed=True)
            if action == "previewUpgrade":
                assert payload == dict(account=7, principal="10")
                if state == "no_fee":
                    return route.fulfill(json={"code": 0, "msg": "暂时无法读取费用"})
                data = dict(base="81.62" if width == 1366 else "78.12",
                            cost="74.20" if width == 1366 else "71.02", currency="CNY", serviceFee="0.10",
                            openingFee="0.50", factor="7.000000" if width == 1366 else "6.700000", rechargeRate="0")
            if action == "saveUpgradeDraft":
                assert payload == dict(account=7, confirm=True, currency="CNY", pricing="regional_10", autoRechargeCapUsd="600.00")
                data = dict(id=13, category=8, created=True, listed=False)
            if action == "publishUpgrade":
                assert payload["confirm"] is True and payload["account"] == 7
                if payload["trial"] == 404:
                    return route.fulfill(json={"code": 0, "msg": "请填写有效的测试会员 ID"})
                data = {**upgrade_state, "mode": payload["mode"], "trial": payload["trial"], "cardId": payload["cardId"]}
            if action == "reconcileUpgrade":
                assert payload == dict(account=7, confirm=True, tradeNo="123456", taskId="", notSubmitted=True)
                data = dict(tradeNo="123456", delivered=False, status="MaplePass 会员升级未受理")
        if url.path == "/admin/api/store/maple":
            assert parse_qs(request.post_data)["id"] == ["7"]
            data = {"walletBalanceUsdt": "22.40"}
        return route.fulfill(json=dict(code=200, data=data))

    def snap(name):
        if out:
            page.screenshot(path=str(out / f"desk-{name}-{width}.png"))

    def check_layout():
        issues = page.locator("#maple-desk").evaluate("""host => {
            const issues = [];
            for (const node of host.querySelectorAll('button, select, input, label, p, summary, h2, h3, a')) {
                const r = node.getBoundingClientRect();
                if (!r.width || !r.height) continue;
                const style = getComputedStyle(node);
                if (r.left < -1 || r.right > innerWidth + 1) issues.push('clipped: ' + node.tagName + node.className);
                if (node.matches('input,select') && (!node.labels.length || parseFloat(style.fontSize) < 16)) issues.push(node.name);
                if (node.matches('button,a,summary') && !node.textContent.trim()) issues.push('unnamed');
                if (node.matches('input:not([type=checkbox]),select,button') && r.height < 40) issues.push('small: ' + node.tagName);
            }
            if (host.scrollWidth > host.clientWidth + 1) issues.push('overflow');
            return issues;
        }""")
        assert not issues, issues

    page.route("**/*", respond)
    page.set_default_timeout(5500)
    page.goto("https://local.test/admin/maple/index")
    host = page.locator("#maple-desk")

    def get(name):
        return host.locator(f'[data-desk="{name}"]')

    def field(name):
        return host.locator(f'[name="{name}"]')

    def wait_text(name, value):
        page.wait_for_function("([n,t]) => document.querySelector('[data-desk='+n+']').textContent.includes(t)", arg=[name, value])
        get(name).wait_for(state="visible")

    try:
        if width == 390:
            get("key").wait_for(state="visible")
            check_layout()
            snap("connect")
            get("key").fill("mp_live_bad")
            get("save").click()
            wait_text("error", "核对密钥")
            assert not get("key").input_value()
            get("key").fill("mp_live_fixture")
            get("save").click()
        wait_text("list", "ChatGPT Plus")
        assert not get("connect").is_visible() and not get("key").input_value()
        assert "未上架或已隐藏" in get("list").inner_text()
        assert "Credits" not in get("list").inner_text()
        assert len([x for x in posts if x[0] == "connect"]) == (2 if width == 390 else 0)
        check_layout()
        snap("plans")
        get("tools").click()
        panel = page.locator('dialog[aria-labelledby="mp-title"]')
        panel.wait_for(state="visible")
        panel.get_by_role("button", name="查询钱包余额", exact=True).click()
        panel.get_by_text("22.40", exact=True).first.wait_for()
        page.keyboard.press("Escape")
        get("extras").locator("summary").click()
        get("upgrades").click()
        assert panel.locator("select[name=operation]").input_value() == "config"
        page.keyboard.press("Escape")
        opener = host.get_by_role("button", name="试算与开放")
        opener.focus()
        page.keyboard.press("Enter")
        assert not host.get_by_role("button", name="上架升级商品").count()
        assert get("upgrade").is_visible() and get("principal").evaluate(
            "s => s === document.activeElement && getComputedStyle(s).outlineStyle !== 'none'")
        assert get("upgrade").locator("input:visible,select:visible,textarea:visible").count() == 1
        assert get("principal").get_attribute("type") == "number"
        assert "10%" in get("upgrade").inner_text() and "600" in get("upgrade").inner_text()
        get("principal").fill("600.000001")
        get("calculate").click()
        assert not any(p[0] == "previewUpgrade" for p in posts)
        state = "no_fee"
        get("principal").fill("10")
        page.keyboard.press("Enter")
        wait_text("upgradeError", "无法读取费用")
        assert not get("totals").inner_text()
        state = "normal"
        get("calculate").click()
        wait_text("totals", "81.62" if width == 1366 else "78.12")
        totals = get("totals").inner_text()
        assert ("74.20 CNY" if width == 1366 else "71.02 CNY") in totals
        assert "开卡预留 0.50 USDT" in totals and "通道费 0.10 USDT" in totals
        assert not any(p[0] == "saveUpgradeDraft" for p in posts)
        check_layout()
        snap("regional")
        get("principal").fill("11")
        assert not get("totals").inner_text()
        get("draft").evaluate("b => {b.click(); b.click()}")
        wait_text("receipt", "#13")
        assert "未上架" in get("receipt").inner_text() and len([p for p in posts if p[0] == "saveUpgradeDraft"]) == 1
        # Opening to everyone without a successful upgrade needs an explicit risk confirmation.
        assert get("draftArea").is_hidden() and get("access").is_visible() and get("reconcile").is_visible()
        assert "真实升级成功" in get("accessState").inner_text()
        assert get("trialField").is_hidden()
        dialogs = []
        page.once("dialog", lambda box: (dialogs.append(box.message), box.dismiss()))
        get("mode").select_option("open")
        get("saveAccess").click()
        assert "升级失败" in dialogs[0] and not any(p[0] == "publishUpgrade" for p in posts)
        get("mode").select_option("trial")
        get("saveAccess").click()
        assert not any(p[0] == "publishUpgrade" for p in posts)
        get("trial").fill("404")
        get("saveAccess").click()
        wait_text("upgradeError", "会员 ID")
        get("trial").fill("5")
        get("cardId").fill("2011523")
        get("saveAccess").evaluate("b => {b.click(); b.click()}")
        wait_text("receipt", "仅测试会员可购买 #5")
        assert [p[1]["trial"] for p in posts if p[0] == "publishUpgrade"] == [404, 5]
        assert posts[-1][1]["mode"] == "trial" and posts[-1][1]["cardId"] == "2011523"
        assert "/item/13" in host.locator('[data-desk="upgradeSummary"]').inner_text()
        get("tradeNo").fill("123456")
        get("notSubmitted").check()
        check_layout()
        snap("access")
        get("saveReconcile").click()
        wait_text("receipt", "123456")
        check_layout()
        page.keyboard.press("Escape")
        get("upgrade").wait_for(state="hidden")
        assert opener.evaluate("node => document.activeElement === node")
        first = host.get_by_role("button", name="选择上架 ChatGPT Plus")
        first.focus()
        page.keyboard.press("Enter")
        assert field("region").evaluate("s => s === document.activeElement && getComputedStyle(s).outlineStyle !== 'none'")
        assert field("region").locator("option").count() == 3
        field("region").select_option("PH")
        field("category").select_option("2")
        get("estimate").click()
        assert field("cost").input_value() == "112.16"
        field("price").fill("100")
        get("actions").locator("button").click()
        assert not get("review").is_visible()
        field("region").select_option("JP")
        assert not field("cost").input_value() and not field("price").input_value() and get("estimate").is_hidden()
        field("region").select_option("PH")
        get("estimate").click()
        field("price").fill("150.55")
        check_layout()
        snap("form")
        get("actions").locator("button").click()
        assert "150.55" in get("summary").inner_text() and not any(p[0] == "publish" for p in posts)
        page.keyboard.press("Escape")
        assert get("dialog").is_visible() and get("review").is_hidden()
        get("actions").locator("button").click()
        state = "unavailable"
        get("publish").click()
        wait_text("problem", "暂不可用")
        assert not field("price").is_disabled()
        state = "normal"
        get("actions").locator("button").click()
        check_layout()
        snap("confirm")
        get("publish").evaluate("b => {b.click(); b.click()}")
        get("dialog").wait_for(state="hidden")
        wait_text("status", "#12")
        assert len([p for p in posts if p[0] == "publish"]) == 2
        assert posts[-1][1]["planId"] == "plus-monthly" and posts[-1][1]["checkoutCountry"] == "PH"
        assert "#12" in get("list").inner_text()
        page.evaluate("document.documentElement.dataset.theme='dark'")
        host.get_by_role("button", name="选择上架 ChatGPT Pro 5x").click()
        field("region").select_option("JP")
        assert field("cost").input_value() == "200.00" and not field("maximum").is_editable()
        check_layout()
        snap("dark")
        page.keyboard.press("Escape")
        for state, target, message in [("error", "error", "读取错误"), ("empty", "status", "没有可自动发码"),
                                       ("no_category", "list", "前往分类管理"), ("wholesale", "list", "需要卡台钱包授权"),
                                       ("normal", "list", "ChatGPT Plus")]:
            get("refresh").click()
            wait_text(target, message)
            if state == "wholesale":
                assert not host.get_by_role("button", name="试算与开放").count()
            check_layout()
        assert not errors, errors
        assert not page.evaluate("()=>[...Object.values(localStorage), ...Object.values(sessionStorage)].join().includes('mp_live_')")
        print(f"{width}px: standalone desk, draft, preview, category, price, confirmation, stale offer, dialogs and recovery passed")
    except Exception:
        snap("failed")
        print("Desk check failed", width, errors, [p[0] for p in posts], host.inner_text()[:300])
        raise


if __name__ == "__main__":
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel="chrome", headless=True,
            args=["--disable-background-networking", "--disable-component-update"])
        for size in [(1366, 900), (390, 844), (320, 690)]:
            context = browser.new_context(viewport={"width": size[0], "height": size[1]},
                is_mobile=size[0] < 600, has_touch=size[0] < 600, reduced_motion="reduce", service_workers="block")
            check_desk(context.new_page(), size[0])
            if not os.environ.get("MAPLE_DESK_ONLY"):
                check_page(context.new_page(), size[0])
            context.close()
        browser.close()
