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

**这不是完整的多租户 SaaS 成品。** 当前缺少租户/管理员网页、充值支付、SaaS 用量计费、自动红包、后台审计/MFA、完整并发测试和生产恢复自动化。不要用于托管真实资金。

## Laravel 12 迁移预览\n\n正式 Laravel 12 后端已加入 `backend/laravel`，当前仅作为并行预览，不会自动替换 Pilot API。待业务服务、认证和迁移完成后再切换公网入口。启动预览：`docker compose --profile laravel up -d --build laravel-api`。\n\n## 服务器部署

完整步骤见 [docs/DEPLOY_SERVER.md](docs/DEPLOY_SERVER.md)。

快速开始：

```bash
git clone --depth 1 --branch bootstrap/minimal https://github.com/jintu2027/airphone.git
cd airphone
cp .env.example .env
# 编辑 .env：设置域名、数据库密码、独立 APP_ENCRYPTION_KEY
docker compose up -d --build
```

## 本地初始化脚本

Windows：`scripts/bootstrap.ps1`；macOS/Linux：`bash scripts/bootstrap.sh`。这些脚本仅初始化 Vue 3 + TypeScript 管理端开发环境。当前 API 是轻量 PHP 8.3 + PDO pilot 服务，不是 Laravel 12；部署服务器请按 DEPLOY_SERVER.md 操作。

## 账务边界

- 群内 U 是内部记账单位，不代表 USDT，不支持提现或现金兑换。
- 群内 U 账本与 SaaS 服务余额必须完全隔离。
- 金额使用 DECIMAL(20,4)，业务代码禁止浮点运算。
- 所有余额变动应通过账本记录和数据库事务。
- 不得提交真实 Bot Token、支付凭据、私钥或服务器 .env。
