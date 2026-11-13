# Sydney AI 商城

本目录包含首页视觉原型 `index.html` 和基于 SimpleCard 的商城源码 `simplecard/`。

SimpleCard 是 MIT 授权的数字商品商城，原项目及许可证见 `simplecard/README.zh.md` 和 `simplecard/LICENSE`。当前已设置 Sydney AI 的初始站点名称和首页元数据。

## 本地开发

前端需要 Node.js 20+ 和 pnpm，后端需要 Java 22、Maven 3.9+ 和 PostgreSQL 18+。完整配置与启动步骤见 `simplecard/README.zh.md`。在 `simplecard/` 目录执行：

```powershell
pnpm install --frozen-lockfile
pnpm dev:web
```

前端默认访问本机 8083 端口的后端。后端和数据库未启动时，前端不能完成商品、登录、下单等业务。

## 接入状态

商城源码包含商品、购物车、订单、后台和卡密发放功能。支付通道、供应商、商品、库存及实际交付方式尚未配置。卡密发放与自动为用户已有账号充值是不同的交付方式，后者需要对接供应商接口。

初始化数据含公开的默认管理员账户。上线前需要更换管理员凭据、设置独立密钥并检查安全配置；切勿将原始默认配置直接公开部署。

## 代码托管与迁移

建议使用 GitHub 私有仓库存放本目录的源码、许可证和部署配置。`.gitignore` 排除了依赖、构建产物、环境变量、私钥和上传文件；提交前仍需检查变更，确保没有凭据或客户数据。

代码仓库不包含运行中的数据库、卡密库存、订单、用户、上传文件或服务器上的配置。迁移时还需单独备份 PostgreSQL 数据库、上传文件和服务器上的 `.env`，并通过安全渠道恢复。部署配置见 `simplecard/docker-compose.sydney.yml`，恢复后需重新配置域名、HTTPS、支付回调并验证服务。
