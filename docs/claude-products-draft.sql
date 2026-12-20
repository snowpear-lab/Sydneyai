-- Claude 商品草稿
-- 用途：导入到异次元店铺的 MySQL 数据库，创建两款下架商品。
-- 导入后请在后台补充成本价、售价、库存及发货内容，再手动上架。
-- 执行前请确认数据库表前缀为 acg_，并先做好数据库备份。

SET NAMES utf8mb4;
START TRANSACTION;

INSERT INTO `acg_category` (`name`, `sort`, `create_time`, `owner`, `status`, `hide`)
SELECT 'Claude 商品', 10, NOW(), 0, 1, 0
WHERE NOT EXISTS (
    SELECT 1 FROM `acg_category`
    WHERE `name` = 'Claude 商品' AND `owner` = 0
);

SET @claude_category_id := (
    SELECT `id` FROM `acg_category`
    WHERE `name` = 'Claude 商品' AND `owner` = 0
    ORDER BY `id` ASC LIMIT 1
);

INSERT INTO `acg_commodity`
    (`category_id`, `name`, `description`, `cover`, `factory_price`, `price`, `user_price`,
     `status`, `owner`, `create_time`, `api_status`, `code`, `delivery_way`,
     `delivery_message`, `sort`, `leave_message`)
SELECT
    @claude_category_id,
    'Claude 新加坡版｜实体卡支付免 K',
    '<h3>商品介绍</h3><p>新加坡地区支付环境，使用实体卡完成支付，免额外 KYC。账号交付后可登录使用。</p><h3>商品特点</h3><ul><li>新加坡实体卡支付</li><li>免额外身份验证</li><li>首次登录验收</li><li>支持后续续费</li></ul><h3>售后说明</h3><ul><li>仅质保首次登录无法正常使用的问题</li><li>首次登录成功后视为验收完成</li><li>因违规操作、滥用服务、共享账号、频繁切换环境或平台风控导致的封号不在质保范围内</li><li>续费条件及价格以当前库存为准</li><li>不承诺永久有效或长期不封号</li></ul>',
    '/product-images/claude-singapore-product.png',
    0.00, 0.00, 0.00,
    0, 0, NOW(), 0, 'claude-sg-card-nokyc', 1,
    '付款后按订单信息人工发货', 10, '请在订单备注中填写需要说明的信息'
WHERE NOT EXISTS (
    SELECT 1 FROM `acg_commodity` WHERE `code` = 'claude-sg-card-nokyc'
);

INSERT INTO `acg_commodity`
    (`category_id`, `name`, `description`, `cover`, `factory_price`, `price`, `user_price`,
     `status`, `owner`, `create_time`, `api_status`, `code`, `delivery_way`,
     `delivery_message`, `sort`, `leave_message`)
SELECT
    @claude_category_id,
    'Claude 美区版｜实体卡支付免 K',
    '<h3>商品介绍</h3><p>美国地区支付环境，使用实体卡完成支付，免额外 KYC。账号交付后可登录使用。</p><h3>商品特点</h3><ul><li>美国实体卡支付</li><li>免额外身份验证</li><li>首次登录验收</li><li>支持后续续费</li></ul><h3>售后说明</h3><ul><li>仅质保首次登录无法正常使用的问题</li><li>首次登录成功后视为验收完成</li><li>因违规使用、异常登录、共享账号、频繁切换环境或平台风控导致的封号不在质保范围内</li><li>续费条件及价格以当前库存为准</li><li>不承诺永久有效或长期不封号</li></ul>',
    '/product-images/claude-us-product.png',
    0.00, 0.00, 0.00,
    0, 0, NOW(), 0, 'claude-us-card-nokyc', 1,
    '付款后按订单信息人工发货', 20, '请在订单备注中填写需要说明的信息'
WHERE NOT EXISTS (
    SELECT 1 FROM `acg_commodity` WHERE `code` = 'claude-us-card-nokyc'
);

COMMIT;

