# Airphone｜Telegram 群红包 SaaS

当前分支：`bootstrap/minimal`

## 最小工程初始化

本分支提供项目初始化脚本、环境变量模板、MySQL 8.4 / Redis 7.4 本地服务配置。Laravel 与 Vue 项目由脚本实际创建，避免提交不完整或伪造的框架源码。

### 环境要求
- PHP 8.3+
- Composer 2
- Node.js 20+
- npm
- Docker Compose

### Windows PowerShell
```powershell
git clone --depth 1 --branch bootstrap/minimal https://github.com/jintu2027/airphone.git
cd airphone
.\scripts\bootstrap.ps1
docker compose up -d
```

### macOS / Linux
```bash
git clone --depth 1 --branch bootstrap/minimal https://github.com/jintu2027/airphone.git
cd airphone
bash scripts/bootstrap.sh
docker compose up -d
```

### 启动开发服务
```bash
cd backend && php artisan serve
```
另开终端：
```bash
cd frontend && npm run dev
```

## 当前范围

这只是最小初始化层，不代表红包 SaaS 已完成。业务实现进度见 [docs/IMPLEMENTATION_STATUS.md](docs/IMPLEMENTATION_STATUS.md)。

## 关键边界
- 群内 U 是内部记账单位，不代表 USDT，不支持提现或现金兑换。
- 群内 U 账本与 SaaS 服务余额完全隔离。
- 资金数值使用定点小数与 BCMath；禁止使用浮点数处理金额。
- 不得提交真实密钥、Bot Token、支付凭据或生产环境配置。
