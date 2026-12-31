# Airphone｜Telegram 群红包 SaaS

当前开发分支：`bootstrap/minimal`

## 当前可运行范围

此分支已包含一个可部署的 PHP 8.3 + MySQL 8.4 + Redis + Caddy HTTPS pilot slice：

- Telegram Bot Webhook 的路径与 Header Secret 双重校验
- Bot Token 使用 sodium secretbox 加密存储
- `/start`、`/balance`、`/redpacket 金额 份数` 命令
- Inline button 红包领取回调
- U 余额冻结、领取转账、唯一领取约束及账本记录
- Telegram Webhook received/processing/processed/failed 状态、失败重试和超时租约回收
- Telegram 消息持久化 Outbox，worker 发送；网络结果不确定时标记 unknown，不盲目重发
- 红包创建与领取幂等，避免 webhook 重放导致重复扣款/重复入账
- 红包默认24小时过期，未领取冻结余额自动退款 worker
- 红包结束时记录最低领取金额候选人，同金额按最早领取时间优先
- Docker Compose + Caddy 自动 HTTPS
- Bot CLI 初始化和操作员 U 额度分配 CLI

**这不是完整的多租户 SaaS 成品。** 当前缺少生产级管理员认证/RBAC/MFA、租户/管理员完整网页、充值支付、SaaS 用量计费、自动红包、后台审计和生产恢复自动化。不要用于托管真实资金。

## Laravel 12 后端迁移

`backend/laravel` 已加入 Laravel 12 应用骨架，现有 `Airphone\\RedPacketService` 已通过 Laravel Service Container 绑定到 Laravel 当前 PDO 连接，避免创建第二条独立数据库连接。该服务仍复用 Pilot 的 MySQL 表结构和事务逻辑；迁移测试与生产切换必须等 CI、数据库集成和并发测试完成后再进行。Laravel 预览服务不会自动替换 Pilot API。

启动预览：

```bash
docker compose --profile laravel up -d --build laravel-api
```

## Vue 3 管理端

`frontend` 已加入 Vue 3 + TypeScript + Vite + Element Plus + Pinia + Vue Router 管理端基础项目，包含总览、租户管理、Telegram Bot 页面入口。总览会请求 `/api/health`。租户与 Bot 页面目前是明确标注的开发占位页，不代表相关后端 API 已完成。

本地开发：

```bash
cd frontend
npm install
npm run dev
```

生产构建与类型检查：

```bash
npm run build
```

可通过 `VITE_API_BASE_URL` 设置 API 基础地址（默认 `/api`）。

## 服务器部署

完整步骤见 [docs/DEPLOY_SERVER.md](docs/DEPLOY_SERVER.md)。公网目前仍使用已验收范围内的 Pilot API；Laravel 和 Vue 管理端尚未切换为正式生产入口。

快速开始：

```bash
git clone --depth 1 --branch bootstrap/minimal https://github.com/jintu2027/airphone.git
cd airphone
cp .env.example .env
# 编辑 .env：设置域名、数据库密码、独立 APP_ENCRYPTION_KEY
docker compose up -d --build
```

## 账务边界

- 群内 U 是内部记账单位，不代表 USDT，不支持提现或现金兑换。
- 群内 U 账本与 SaaS 服务余额必须完全隔离。
- 金额使用 DECIMAL(20,4)，业务代码禁止浮点运算。
- 所有余额变动应通过账本记录和数据库事务。
- 不得提交真实 Bot Token、支付凭据、私钥或服务器 .env。
