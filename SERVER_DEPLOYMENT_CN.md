# Airphone SaaS 服务器部署手册（中文）

版本基准：本手册随 Git 提交版本生成。请核对 ZIP 内 BUILD_COMMIT.txt 和 SHA256SUMS。

**部署边界：** 当前仓库包含 Pilot API、Telegram 红包核心、Vue 管理前端和 Laravel 12 管理/API 服务。CI 全绿代表自动化构建与测试通过，不等于已完成真实服务器、Telegram、Stripe、浏览器或灾备验收。请先用测试域名和测试群部署，不要直接承载真实资金。

## 1. 服务器准备

建议 Ubuntu 24.04 LTS 64 位，至少 2 vCPU、4 GB RAM、40 GB SSD；域名 A 记录指向服务器公网 IP。云防火墙仅开放 TCP 22（限制来源 IP）、80、443。不要开放 3306、6379 或任何容器内部端口。

安装基础工具：

    sudo apt update
    sudo apt install -y ca-certificates curl git unzip openssl

按 Docker 官方 APT 仓库安装 Engine 和 Compose 插件：

    sudo install -m 0755 -d /etc/apt/keyrings
    sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    sudo chmod a+r /etc/apt/keyrings/docker.asc
    sudo tee /etc/apt/sources.list.d/docker.sources >/dev/null <<EOF
    Types: deb
    URIs: https://download.docker.com/linux/ubuntu
    Suites: $(. /etc/os-release && echo ${UBUNTU_CODENAME:-$VERSION_CODENAME})
    Components: stable
    Architectures: $(dpkg --print-architecture)
    Signed-By: /etc/apt/keyrings/docker.asc
    EOF
    sudo apt update
    sudo apt install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
    sudo systemctl enable --now docker
    sudo docker run --rm hello-world
    sudo docker compose version

生产环境建议使用 Docker 官方 APT 仓库，不建议使用 convenience install 脚本。参考：[Docker 官方 Ubuntu 安装说明](https://docs.docker.com/engine/install/ubuntu/)。

注意：Docker 发布端口可能绕过部分 UFW 规则。请同时配置云厂商安全组，并确认只发布本项目 Compose 中的 80/443；不要给 MySQL/Redis 添加公网 ports。

## 2. 上传 ZIP 并解压

先下载 GitHub Actions 生成的 airphone-deployment-bundle.zip，在电脑上解压外层 artifact 包，并在包含 SHA256SUMS 的目录验证：

    sha256sum -c SHA256SUMS

确认通过后，将其中的 airphone-deployment.zip 上传到服务器，例如放在 /opt：

    sudo mkdir -p /opt/airphone
    sudo chown "$USER":"$USER" /opt/airphone
    cd /opt/airphone
    unzip /path/to/airphone-deployment.zip
    cd airphone
    cat BUILD_COMMIT.txt

源码 ZIP 内含完整 Git 跟踪源码、部署脚本、BUILD_COMMIT.txt 和本手册；不包含 .git、node_modules、运行时 vendor 或真实 .env。SHA256SUMS 位于外层 artifact 包，用于在上传前验证源码 ZIP。
## 3. 配置域名与密钥

    cp .env.example .env
    chmod 600 .env
    openssl rand -hex 32
    openssl rand -hex 32
    openssl rand -hex 32
    nano .env

将三组不同随机值分别填入 DB_PASSWORD、DB_ROOT_PASSWORD、APP_ENCRYPTION_KEY。每组至少 32 字符，数据库用户密码与 root 密码必须不同。DOMAIN 填真实域名，不带协议和路径。

生成 Laravel 专用密钥：

    printf 'base64:%s\\n' "$(openssl rand -base64 32 | tr -d '\\n')"

将完整输出填入 LARAVEL_APP_KEY。不要与 APP_ENCRYPTION_KEY 复用。首次测试保持 ADMIN_MFA_REQUIRED=true、ADMIN_ALLOW_BEARER_TOKENS=false、TELEGRAM_WEBHOOKS_ENABLED=false。Stripe 暂时留空；启用 Stripe 测试模式时再同时配置 STRIPE_SECRET_KEY 和 STRIPE_WEBHOOK_SECRET。

妥善保存 APP_ENCRYPTION_KEY、LARAVEL_APP_KEY 和数据库密码。丢失加密密钥可能导致已加密 Bot Token 或 MFA 数据无法恢复。不要把 .env 提交到 GitHub 或放进部署 ZIP。

    chmod 600 .env
    bash deploy/preflight.sh --with-laravel

预检会校验必填项、密钥长度、数据库密码是否不同、Stripe 配置是否成对、Docker Compose 配置和 .env 权限。它不会启动容器、迁移数据库或访问 Telegram/Stripe。出现错误先修复，不要跳过。

## 4. 启动服务

确认 DNS 已指向本机，云防火墙允许 80/443 入站。首次启动建议启用 Laravel profile，让 Vue 管理台和 Laravel 管理 API 同时运行：

    docker compose --profile laravel config --quiet
    docker compose --profile laravel up -d --build
    docker compose ps

查看日志：

    docker compose logs --tail=150 mysql api frontend caddy
    docker compose --profile laravel logs --tail=150 laravel-api laravel-scheduler

Caddy 会自动申请 HTTPS 证书。若失败，检查 DNS、云防火墙以及 80/443 是否被其他服务占用。健康检查：

    curl -fsS https://YOUR_DOMAIN/api/health
    curl -I https://YOUR_DOMAIN/

将 YOUR_DOMAIN 替换为实际域名。不要将数据库、Redis 或内部容器端口暴露到公网。

## 5. 初始化 Laravel 与管理员

首次部署且 MySQL 初始化完成后，执行 migrations：

    docker compose --profile laravel exec laravel-api php artisan migrate --force

不要在已有数据的环境运行 migrate:fresh。创建平台超级管理员：

    docker compose --profile laravel exec laravel-api php artisan admin:create admin@YOUR_DOMAIN --name="Platform Admin" --super-admin

按提示设置至少 14 位强密码。然后访问 https://YOUR_DOMAIN/ 登录，完成强制 MFA/TOTP 绑定并妥善保管一次性恢复码。管理员认证使用 HttpOnly Cookie，不要把令牌复制到浏览器 localStorage。

创建租户管理员时使用 --tenant=TENANT_ID 参数，不要授予不必要的超级管理员权限。

## 6. Telegram Bot 测试

1. 在 Telegram 通过 BotFather 创建测试 Bot。
2. 将 Bot 加入测试群并提升为管理员，授予发送消息及接收必要群组更新的权限。
3. 在服务器运行：

    docker compose exec -e BOT_TOKEN='替换为真实Bot Token' \
      -e TENANT_NAME='Pilot tenant' \
      -e WEBHOOK_BASE_URL='https://YOUR_DOMAIN' \
      api php /var/www/html/bin/provision_bot.php

命令成功后会输出 Webhook URL。该 URL 属于敏感信息，不要公开。随后按项目流程绑定群组，测试余额、红包创建、领取、过期和退款。U 是系统内部记账单位，不代表法币或可提现资产。首次测试仅使用测试租户和内部测试额度。

首次部署保持 TELEGRAM_WEBHOOKS_ENABLED=false。未验证 Laravel Telegram Webhook 路由和 Bot 更新处理前，不要打开此开关。

## 7. 备份与恢复

本地备份：

    mkdir -p backups
    chmod 700 backups
    bash deploy/backup-mysql.sh

异地加密备份需安装 age 和 rclone，并配置私有对象存储 remote：

    sudo apt update
    sudo apt install -y age rclone

    AGE_RECIPIENT='age1你的公钥recipient' \
    RCLONE_REMOTE='s3:你的私有bucket/airphone' \
    bash deploy/backup-offsite.sh

脚本只上传 age 加密备份和 SHA-256 校验文件。请在云存储侧设置私有访问、版本控制、生命周期保留、访问日志和对象锁；脚本不会自动配置云端保留策略。age 私钥应离线保管，不能放在应用服务器和同一个备份桶内。

恢复属于破坏性操作。先停止所有写入服务，保留 MySQL 运行，再执行：

    docker compose stop api outbox-worker
    docker compose --profile laravel stop laravel-api laravel-scheduler

    AGE_IDENTITY=/secure/airphone-backup.agekey \
    RCLONE_REMOTE_ARCHIVE='s3:你的私有bucket/airphone/备份文件.sql.gz.age' \
    RESTORE_CONFIRM=YES RESTORE_WRITES_QUIESCED=YES \
    bash deploy/restore-offsite.sh

恢复脚本会校验远端 SHA-256、解密、检查 gzip，并在导入前创建安全备份。恢复后保持写入服务停止，核对 migration 版本、账本和租户数据，再启动：

    docker compose --profile laravel up -d
    docker compose ps

不要在生产故障时才第一次演练恢复。先在可丢弃的测试环境完成完整恢复演练。

## 8. 常用运维命令

    docker compose ps
    docker compose logs -f --tail=100 api outbox-worker caddy
    docker compose --profile laravel logs -f --tail=100 laravel-api laravel-scheduler
    docker compose restart api
    docker compose --profile laravel up -d --build
    bash deploy/preflight.sh --with-laravel

不要使用 docker compose down -v 作为常规重启方式，它会删除数据库等命名卷，可能造成永久数据丢失。

## 9. 上线验收清单

- [ ] DNS、TLS 证书、80/443 访问正常。
- [ ] .env 权限为 600，密钥有独立安全备份。
- [ ] 所有预期容器正常，/ 和 /api/health 可访问。
- [ ] 管理员登录、强制 MFA、退出登录正常。
- [ ] 验证租户隔离和管理员权限边界。
- [ ] 测试 Bot Webhook、群绑定、红包创建/领取/过期和 Outbox。
- [ ] U 账本对账无差异。
- [ ] Stripe 在测试模式完成支付和 Webhook 验收后才考虑启用。
- [ ] 本地备份成功，异地加密上传校验成功。
- [ ] 在独立测试环境成功恢复过备份。
- [ ] 云存储保留策略、告警、监控和日志轮转已配置。

CI 通过不等于以上真实服务器验收完成。部署后可保留 docker compose ps、健康检查结果和脱敏日志；不要发送 .env、Bot Token、Stripe Secret、MFA 恢复码或数据库备份。
