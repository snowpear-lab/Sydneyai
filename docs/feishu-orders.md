# 飞书群订单通知与操作

网站在主站自营订单付款成功后向指定飞书群发送卡片。卡片展示后台订单 ID、商品、规格、数量、金额和发货状态。授权人员可以在卡片中确认订单或登记退款。

本地手动发货商品产生新订单后，名单内的飞书用户可以在卡片中填写发货内容并点击「确认发货」。成功后，网站保存发货内容，更新订单状态，买家可在原订单中查询。授权人员还可以点击「确认订单」或填写退款原因登记退款。退款登记只进入待审核记录，不会直接从群里执行退款。重复提交同一张卡片会看到已处理状态。上游供货、自动交付和待审核订单的卡片仅展示状态。

群内可以直接发送 18 位订单号，或发送「@机器人 18 位订单号」「@机器人 查单 订单号」「查单 订单 ID」，机器人会回复订单状态卡片。查询结果只展示订单状态、商品、规格、数量、金额和下单/支付时间，不包含卡密、联系方式等敏感内容。

## 配置

1. 在飞书开放平台创建企业自建应用，启用机器人能力，申请「以应用的身份发消息」权限（`im:message:send_as_bot`），将机器人加入通知群。记录 App ID、App Secret 和群 ID（`oc_` 开头）。
2. 在网站后台打开「网站设置 → 飞书订单通知」，填写应用和群信息，保存后点击「向已保存的群发送测试消息」。测试可以在正式通知开关关闭时进行。
3. 需要卡片操作或群内查单时，在飞书开放平台「事件与回调 → 加密策略」中设置 Encrypt Key，复制 Encrypt Key 和 Verification Token 到网站后台并保存。
4. 在飞书开放平台「事件与回调」中把「事件配置」和「回调配置」的请求地址都设置为同一个回调地址：事件配置订阅「接收消息」`im.message.receive_v1`，回调配置订阅「卡片回传交互」`card.action.trigger`。
5. 群内查单需要在权限管理中开通「接收群聊中@机器人消息事件」（`im:message.group_at_msg:readonly`）。如果希望不 @ 机器人、直接发送 18 位订单号也能查询，还需开通「获取群组中所有消息」（`im:message.group_msg`，敏感权限，需要企业管理员审批）。权限名称以飞书后台显示为准。
6. 修改权限、事件或回调配置后发布新的应用版本，机器人才能收到群消息事件。
7. 在网站后台填入获准订单操作人员在此应用下的 Open ID（以 ou_ 开头，每行一个），开启通知并保存。操作人员留空时，群内只接收订单通知和查单结果，卡片操作不可用。

回调地址使用可公开访问的主站 HTTPS 域名，路径为 `/shared/feishu/callback`。发货内容上限为 1000 字。卡片提交的内容会通过飞书传给网站，发货成功后的群卡片只显示订单 ID 和状态。群内查单只查询主站自营订单，且只返回订单状态等非敏感字段。建议先在测试群和测试商品完成一次从支付到查询发货内容的联调。

订单确认和退款登记记录在 feishu_order_action 表中，按订单和操作类型幂等。发送失败会记录到 runtime/log 下的 feishu_order.log，付款和网站后台的手动发货、退款照常可用。群通知不补发已付款的历史订单，发送失败时可在网站后台按原流程处理。

飞书官方文档：[发送消息](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/im-v1/message/create)、[回复消息](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/im-v1/message/reply)、[处理回调](https://open.feishu.cn/document/uAjLw4CM/ukTMukTMukTM/event-subscription-guide/callback-subscription/receive-and-handle-callbacks)、[表单容器](https://open.feishu.cn/document/feishu-cards/card-json-v2-components/containers/form-container)。
