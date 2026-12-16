# 飞书群订单通知与手动发货

网站在主站自营订单付款成功后向指定飞书群发送卡片。卡片展示后台订单 ID、商品、规格、数量、金额和发货状态。群成员可以用卡片里的订单 ID 在网站后台「订单管理」中查单。

本地手动发货商品产生新订单后，名单内的飞书用户可以在卡片中填写发货内容并点击「确认发货」。成功后，网站保存发货内容，更新订单状态，买家可在原订单中查询。重复提交同一张卡片会看到已发货状态。上游供货、自动交付和待审核订单的卡片仅展示状态。

## 配置

1. 在飞书开放平台创建企业自建应用，启用机器人能力，申请「以应用的身份发消息」权限（`im:message:send_as_bot`），发布应用并将机器人加入通知群。记录 App ID、App Secret 和群 ID（`oc_` 开头）。
2. 在网站后台打开「网站设置 → 飞书订单通知」，填写应用和群信息，保存后点击「向已保存的群发送测试消息」。测试可以在正式通知开关关闭时进行。
3. 需要卡片发货时，在飞书开放平台「事件与回调 → 加密策略」中设置 Encrypt Key，复制 Encrypt Key 和 Verification Token 到网站后台并保存。
4. 在飞书开放平台「事件与回调 → 回调配置」中选择「将回调发送至开发者服务器」，填写后台显示的回调地址，添加「卡片回传交互」`card.action.trigger`，发布应用版本。
5. 在网站后台填入获准发货人员在此应用下的 Open ID（`ou_` 开头，每行一个），开启通知并保存。发货人员留空时，群内只接收订单通知。

回调地址使用可公开访问的主站 HTTPS 域名，路径为 `/shared/feishu/callback`。发货内容上限为 1000 字。卡片提交的内容会通过飞书传给网站，发货成功后的群卡片只显示订单 ID 和状态。建议先在测试群和测试商品完成一次从支付到查询发货内容的联调。

发送失败会记录到 `runtime/log` 下的 `feishu_order.log`，付款和网站后台的手动发货照常可用。群通知不补发已付款的历史订单，发送失败时可在网站后台按原流程处理。

飞书官方文档：[发送消息](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/im-v1/message/create)、[处理回调](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/event-subscription-guide/callback-subscription/receive-and-handle-callbacks)、[表单容器](https://open.feishu.cn/document/feishu-cards/card-json-v2-components/containers/form-container)。
