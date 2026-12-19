# MaplePass Wholesale API 对接

后台「店铺共享」新增 `MaplePass Wholesale API` 协议。

配置时填写 MaplePass 的 `mp_live_...` API Key。店铺地址和商户 ID 会由系统固定为 `https://maple1189ai.com` 与 `maple`，密钥只保存在服务端。

该协议使用 MaplePass 的批发商品接口完成以下流程：

- 从 `/api/v1/wholesale/products` 同步商品、USDT 价格和库存状态
- 从 `/api/v1/wholesale/balance` 检查余额并缓存店铺余额
- 通过 `/api/v1/wholesale/orders` 下单，使用本站订单号作为 `idempotency_key`
- 订单未立即交付时，站长在订单管理中点击「重新向上游取货」。系统按上游订单号或原幂等键查询交付结果，核对商品和数量后发货，不重复采购。买家刷新只查看本站状态。

MaplePass 价格单位是 USDT。若本站货币不是 USDT，需要在店铺配置中填写结算汇率，避免把 USDT 价格当作本站货币销售。

Telegram 商品须填写带 @ 的接收用户名。自选 Stars 最少购买 50 颗，单次上限遵循上游商品配置。

本次接入范围是共享店铺的批发商品。请求保留附件指定的 `x-api-key`，并按[官方接入示例](https://maple1189ai.com/guide/faka-api-integration)发送 Bearer 凭据、时间戳和请求签名。虚拟卡管理、直充任务及单独生成自助兑换卡密不在此入口内。
