# Airphone｜Telegram 群红包 SaaS

当前开发分支：`bootstrap/minimal`

## 已有 Pilot 功能

此分支包含 PHP 8.3 + MySQL 8.4 + Redis + Caddy HTTPS Pilot：

- Telegram Bot Webhook 路径与 Header Secret 双重校验
- Bot Token 使用 sodium secretbox 加密存储
- `/start`、`/balance`、`/redpacket 金额 份数`、`/cancelpacket 红包ID`
- Inline button 红包领取、唯一领取约束
- U 余额冻结、领取转账、退款和 Ledger 记录
- Webhook 幂等状态机、红包创建/领取幂等
- 群内用户主动授权自动红包、单笔/每日/总预算限制、定时调度、撤销授权和计划恢复
- 红包过期退款、最小领取者下一轮候选
- 持久化 Telegram Outbox；发送结果不确定时标记 unknown，不盲目重发
- Docker Compose、MySQL、Redis、Caddy 自动 HTTPS

## Laravel 12 管理 API

`backend/laravel` 已加入 Laravel 12 应用，并通过 Laravel Service Container 将既有 `Airphone\\RedPacketService` 绑定到 Laravel 当前 PDO 句柄。已加入：

- Sanctum 管理员登录、登出、个人资料；会话令牌加密后仅通过 HttpOnly Cookie 传输，令牌有效期 8 小时，不向 JavaScript 暴露
- 登录与 MFA 验证限流
- TOTP MFA 密钥设置、启用、停用、一次性恢复码
- MFA challenge 5 分钟过期、最多 5 次尝试、恢复码单次使用
- CLI-only 管理员创建，不开放公开注册
- 租户管理 API、租户上下文校验和基础 RBAC 角色/权限表
- 租户管理员不能跨租户读取数据
- 管理员账号创建/停用、租户角色分配、自定义角色和权限矩阵 API
- Laravel 数据库迁移和 Feature Tests

Laravel API 当前仍是内部预览服务；必须先完成最新 CI、数据库集成/并发验收和安全检查，才考虑切换公网入口。SaaS 余额已与群内 U 完全分账；Telegram Update 用量可按平台配置的费率扣费，费率未配置时只记录不扣款。Stripe Checkout 与签名 Webhook 代码已接入，余额只在支付成功 Webhook 验证后入账；正式环境仍需配置 Stripe 密钥并完成真实支付验收。

## Vue 3 管理控制台

`frontend` 使用 Vue 3 + TypeScript + Vite + Element Plus + Pinia + Vue Router，包含：

- 管理员登录和 MFA 二次验证页面
- 登录态路由保护、HttpOnly Cookie 凭据和租户上下文请求头
- 平台总览与 API 健康状态
- 已连接真实 API 的租户列表/创建页面
- MFA 设置、确认、停用和恢复码展示页面
- Telegram Bot 管理页面和真实 Bot provisioning API 已接入（Laravel Webhook 开关仍默认关闭）
- 群组启停、成员加入/离开/管理员状态、Bot 群内状态、成员搜索和钱包余额只读展示
- SaaS 余额不足用量补扣费操作
- 平台超级管理员只读账务对账和运行异常检查页面（覆盖群内 U、SaaS 余额、充值订单/流水异常及运行队列告警）
- 管理员管理、角色与权限矩阵页面
- SaaS 服务余额、用量、账本、充值订单、套餐与费率页面

本地开发：

```bash
cd frontend
cp .env.example .env
npm install
npm run dev
```

生产构建/类型检查：

```bash
npm run build
```

可用 `VITE_API_BASE_URL` 设置 API 基础地址（默认 `/api`）。


## 自动红包用户命令

自动红包必须由群内 Telegram 用户本人主动授权，管理员不能代替用户创建授权。先确保用户已拥有该群 U 钱包：

```text
/autoauthorize 2 4 6 America/Los_Angeles
/autostart 2 2 60 24
/autostop
/autoresume 计划ID
```

上例表示单笔上限 2 U、每日预算 4 U、总预算 6 U；计划每 60 分钟发出 2 份、有效期 24 小时。执行时仍需有足够的群内 U 可用余额。撤销授权会取消该用户尚未执行的计划。恢复暂停计划仅限原计划发起人。Laravel scheduler 通过 `laravel-scheduler` 容器每分钟执行到期计划；生产启用前仍需完成多进程并发压力测试和 Telegram 实际验收。

## 服务器部署

完整步骤见 [docs/DEPLOY_SERVER.md](docs/DEPLOY_SERVER.md)，账务核对流程见 [docs/RECONCILIATION.md](docs/RECONCILIATION.md)。公网目前仍使用 Pilot API；Laravel API 和 Vue 管理端尚未切换为正式生产入口。

## 账务与安全边界

- 群内 U 是内部记账单位，不代表 USDT，不支持提现或现金兑换。
- 群内 U 账本与 SaaS 服务余额必须完全隔离。
- 金额使用 DECIMAL(20,4)，业务代码禁止浮点运算。
- 所有余额变动必须通过账本记录和数据库事务。
- 不得提交真实 Bot Token、支付凭据、私钥或服务器 .env。
- 不要用于托管真实资金；MFA、RBAC 和管理 API 虽已进入代码，但仍需完整安全审计、部署验收和灾备演练。
