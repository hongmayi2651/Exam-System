# Rocky Linux 9 部署指南

本文按 **Apache HTTP Server + PHP-FPM + MariaDB** 部署在 Rocky Linux 9 上，适用于本项目的原生 PHP 架构。示例将站点放在 `/var/www/linux-exam`，由 Apache 通过 PHP-FPM 执行 PHP；MariaDB 仅监听本机。命令以具备 `sudo` 权限的普通用户执行。

> **生产安全提醒：** `sql/install.sql` 会删除并重建其中定义的数据表，只能用于首次安装空库。不要对已有考试数据的数据库执行。上线前必须更改初始账号密码、使用专用数据库账号，并删除安装自检页和开发测试工具。

## 1. 部署前准备

准备一台已更新的 Rocky Linux 9 服务器，并确认：

- 有 `sudo` 权限，可从内网或受控网络访问服务器；
- 有固定 IP 或域名；如果提供公网访问，应准备 HTTPS 证书；
- 已准备本项目完整文件（包括 `config/`、`lib/`、`sql/`、`uploads/` 等目录）。

首次登录后更新系统并查看可用 PHP 模块流：

```bash
sudo dnf update -y
sudo dnf module list php
```

优先使用系统仓库提供的 PHP 8.x 模块流；如果仓库列出 PHP 8.1，可启用它：

```bash
sudo dnf module enable php:8.1 -y
```

如果没有 `php:8.1`，使用 Rocky Linux 9 当前启用的默认 PHP 模块流即可。安装完成后用 `php -v` 确认版本。本项目需要 PHP 7.0 或更高版本，推荐使用受支持的 PHP 8.x。

## 2. 安装 Apache、PHP 和 MariaDB

```bash
sudo dnf install -y httpd php php-fpm php-cli php-mysqlnd php-mbstring php-json php-common mariadb-server policycoreutils-python-utils
```

`fileinfo` 扩展用于识别附件真实类型，通常随 `php-common` 安装；它是建议项，不是本系统的硬性启动条件。检查关键扩展：

```bash
php -v
php -m | grep -Ei 'PDO|pdo_mysql|mbstring|fileinfo'
```

启用并启动服务：

```bash
sudo systemctl enable --now mariadb
sudo systemctl enable --now php-fpm
sudo systemctl enable --now httpd
sudo systemctl status mariadb php-fpm httpd --no-pager
```

## 3. 初始化 MariaDB 和应用数据库

执行 MariaDB 安全初始化向导，并按现场安全策略设置数据库管理员认证：

```bash
sudo mariadb-secure-installation
```

然后以数据库管理员登录，创建本项目数据库及**专用应用账号**。请将示例密码替换为随机生成的强密码，不要复用管理员密码：

```bash
sudo mariadb
```

在 MariaDB 提示符执行：

```sql
CREATE DATABASE linux_exam
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_general_ci;
CREATE USER 'linux_exam_app'@'localhost' IDENTIFIED BY '替换为随机强密码';
GRANT ALL PRIVILEGES ON linux_exam.* TO 'linux_exam_app'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

这里的 `ALL PRIVILEGES` 只授予本项目数据库，不要将应用配置为数据库 `root` 账号。应用账号不需要远程登录权限。

## 4. 上传项目并设置文件权限

将项目目录上传到服务器临时目录（例如用 SCP、SFTP 或受控发布流程），再复制到站点目录。以下假设上传后路径为 `/tmp/Linux-exam`：

```bash
sudo mkdir -p /var/www/linux-exam
sudo cp -a /tmp/Linux-exam/. /var/www/linux-exam/
```

确认站点根目录下能看到 `index.php`、`config/`、`lib/`、`sql/` 和 `uploads/`。设置代码只读、附件目录可写：

```bash
sudo chown -R root:apache /var/www/linux-exam
sudo find /var/www/linux-exam -type d -exec chmod 0750 {} \;
sudo find /var/www/linux-exam -type f -exec chmod 0640 {} \;
sudo chown -R apache:apache /var/www/linux-exam/uploads
sudo find /var/www/linux-exam/uploads -type d -exec chmod 0750 {} \;
sudo find /var/www/linux-exam/uploads -type f -exec chmod 0640 {} \;
```

Apache/PHP-FPM 只需对代码有读取权限；只有 `uploads/` 需要由 Web 服务写入。不要对整个项目目录执行 `chmod -R 777`。

## 5. 配置应用数据库连接

编辑 `/var/www/linux-exam/config/config.php` 中的数据库设置：

```php
'db' => array(
    'host'    => '127.0.0.1',
    'port'    => 3306,
    'name'    => 'linux_exam',
    'user'    => 'linux_exam_app',
    'pass'    => '替换为上一步设置的随机强密码',
    'charset' => 'utf8mb4',
),
```

请特别检查 `user` 和 `pass`：程序示例配置默认值是 `root` / `root`，**不可直接用于生产环境**。站点部署在域名根路径时 `base_url` 留空；如部署在子目录，例如 `https://example.edu/linux-exam/`，则将 `base_url` 设置为 `/linux-exam`。保持 `LX_DEBUG` 未设置或不等于 `1`，确保调试关闭。

## 6. 配置 Apache 虚拟主机

创建 `/etc/httpd/conf.d/linux-exam.conf`：

```apache
<VirtualHost *:80>
    ServerName exam.example.edu
    DocumentRoot /var/www/linux-exam
    DirectoryIndex index.php

    <Directory "/var/www/linux-exam">
        AllowOverride None
        Options -Indexes +FollowSymLinks
        Require all granted
    </Directory>

    # 配置、程序库、数据库脚本和开发工具不允许经 HTTP 访问。
    <DirectoryMatch "^/var/www/linux-exam/(config|lib|sql|_tools|docs|题库)(/|$)">
        Require all denied
    </DirectoryMatch>

    # 不公开隐藏文件、源码说明、备份和数据库文件。
    <FilesMatch "(^\.|(?i:\.(md|sql|ini|log|bak|conf|csv))$)">
        Require all denied
    </FilesMatch>

    # 上传文件仅用于下载/预览；禁止访问可能被执行或当作活动网页渲染的文件。
    <Directory "/var/www/linux-exam/uploads">
        Options -Indexes -ExecCGI
        <FilesMatch "(?i:\.(php[0-9]?|phtml|phar|cgi|pl|py|sh|html?|svg|shtml|xhtml))$">
            Require all denied
        </FilesMatch>
    </Directory>

    ErrorLog  /var/log/httpd/linux-exam-error.log
    CustomLog /var/log/httpd/linux-exam-access.log combined
</VirtualHost>
```

将 `exam.example.edu` 替换为服务器实际域名；仅用 IP 或内网访问时，也可填写服务器 IP。该配置明确禁用了 `.htaccess` 覆盖规则（项目中的 `.htaccess` 文件为空），因此安全限制由 Apache 虚拟主机配置负责。

检查 Apache 配置并重载：

```bash
sudo apachectl configtest
sudo systemctl reload httpd
```

若服务器使用发行版提供的 PHP-FPM Apache 配置，确认 PHP 文件交由 PHP-FPM 处理：

```bash
sudo grep -R "SetHandler.*php-fpm\|proxy:unix:/run/php-fpm/www.sock" /etc/httpd/conf.d/
```

Rocky Linux 的 `php-fpm` 软件包通常会安装 `/etc/httpd/conf.d/php.conf` 并配置此处理器。如果该配置文件不存在或未配置处理器，需要在虚拟主机内补充：

```apache
<FilesMatch \.php$>
    SetHandler "proxy:unix:/run/php-fpm/www.sock|fcgi://localhost"
</FilesMatch>
```

补充后再次运行 `sudo apachectl configtest` 并重载 Apache。

## 7. 配置 SELinux 和防火墙

保持 SELinux 为 enforcing。为附件目录设置持久化可写上下文，并允许 Apache 连接本机数据库：

```bash
sudo semanage fcontext -a -t httpd_sys_rw_content_t '/var/www/linux-exam/uploads(/.*)?'
sudo restorecon -Rv /var/www/linux-exam
sudo setsebool -P httpd_can_network_connect_db 1
```

如提示该文件上下文规则已存在，用 `semanage fcontext -m` 修改同一路径规则后再次执行 `restorecon`。不要通过关闭 SELinux 来绕过权限问题。

开放 HTTP；如 HTTPS 在本机终止，也需开放 HTTPS：

```bash
sudo firewall-cmd --permanent --add-service=http
sudo firewall-cmd --permanent --add-service=https
sudo firewall-cmd --reload
sudo firewall-cmd --list-services
```

只在实际启用 HTTPS 时保留 HTTPS 规则。MariaDB 端口 `3306` 不应对公网开放；如需跨主机数据库，应另行配置网络访问控制、TLS 和仅限应用主机的来源地址。

### 可选：使用 Let's Encrypt 证书

域名必须已解析到本服务器，并确保公网可以访问 TCP 80/443。若服务器仓库提供 Certbot 和 Apache 插件，可按下列步骤申请并配置证书：

```bash
sudo dnf install -y epel-release
sudo dnf install -y certbot python3-certbot-apache
sudo certbot --apache -d exam.example.edu
sudo certbot renew --dry-run
```

按提示选择将 HTTP 重定向到 HTTPS。若使用学校/企业内网或已有反向代理，则使用组织签发的证书，并在 TLS 实际终止的位置配置证书和 HTTP→HTTPS 跳转；不要同时配置相互冲突的重定向。

## 8. 初始化数据库表

仅首次部署空库时，在项目目录执行：

```bash
cd /var/www/linux-exam
sudo mariadb < sql/install.sql
```

安装脚本创建 `linux_exam` 数据库和完整数据表，并插入初始管理员、教师账号。脚本本身会 `DROP TABLE` 并重建表，因此重复执行会清空已有考试数据。

已有系统升级时不要执行 `sql/install.sql`。先备份数据库和 `uploads/`，再核对当前版本的升级说明及 `sql/upgrades/` 中尚未执行的升级脚本，按版本顺序执行；不要盲目重复执行升级文件。

## 9. PHP 上传及运行参数

编辑 `/etc/php.ini`，确认或设置：

```ini
date.timezone = Asia/Shanghai
file_uploads = On
upload_max_filesize = 20M
post_max_size = 24M
max_file_uploads = 20
max_execution_time = 120
```

`post_max_size` 必须大于 `upload_max_filesize`。如果在管理后台将单附件上限调高，PHP 的这两个值也要相应调高。应用默认单个附件上限为 20 MB，每题最多 6 个；PHP、Web 服务器或系统设置中的限制，以实际生效的最小值为准。

重启 PHP-FPM 和 Apache 使设置生效：

```bash
sudo systemctl restart php-fpm httpd
```

## 10. 浏览器自检与首次登录

部署完成后先访问：

```text
http://exam.example.edu/install_check.php
```

或将域名替换为实际地址。确认 PHP 版本、`pdo_mysql`、`mbstring`、`uploads/` 可写、数据库连接和 13 张表均通过。检查结束后：

1. 访问站点登录页，使用 `sql/install.sql` 提供的初始账号登录：
   - 管理员：`admin` / `Admin@123`
   - 教师：`teacher` / `Teacher@123`
2. 首次登录按提示修改密码；不要把初始密码发给学生或继续用于生产。
3. 由教师登录考试看板，设置终端切换授权口令。
4. 管理后台按需创建用户/班级，并通过「题库管理」导入项目中的 `题库/questions.csv`。
5. 使用教师账号检查考试创建、学生登录、答题保存、附件上传、交卷、阅卷和成绩导出。

## 11. 上线加固清单

正式开放前逐项确认：

- 已启用 HTTPS；公网或跨网段访问不得以明文 HTTP 传输账号密码。
- 已更改管理员和教师初始密码，并为数据库应用账号设置独立强密码。
- `config/config.php` 使用专用数据库账号，调试关闭。
- 自检完成后删除安装检查页和开发工具：

  ```bash
  sudo rm -f /var/www/linux-exam/install_check.php
  sudo rm -rf /var/www/linux-exam/_tools
  ```

- 不要把数据库备份放在 Web 目录；限制 SSH、数据库和管理入口的网络来源。
- 已建立数据库与附件备份，并做过恢复演练。
- Apache 不允许列目录，且 HTTP 无法读取 `config/`、`lib/`、`sql/`、`_tools/`、文档和题库目录。
- `uploads/` 可由 PHP 写入，但不能执行脚本；SELinux 保持 enforcing。
- 生产环境不运行 `_tools/db_reset.php`、`_tools/e2e_test.php` 或 `_tools/edge_test.php`；这些脚本会改写数据，只能在隔离测试库使用。

若对外提供服务，建议将 TLS 配置在 Apache 或受信任的反向代理上，并设置定期系统补丁、日志轮转与备份保留策略。

## 12. 备份与恢复

备份文件应保存到 Web 根目录之外，并由受限账号保护。示例：

```bash
sudo install -d -m 0700 /var/backups/linux-exam
sudo mariadb-dump --single-transaction --default-character-set=utf8mb4 linux_exam \
  | gzip | sudo tee "/var/backups/linux-exam/db-$(date +%F-%H%M).sql.gz" >/dev/null
sudo tar -czf "/var/backups/linux-exam/uploads-$(date +%F-%H%M).tar.gz" \
  -C /var/www/linux-exam uploads
sudo chmod 0600 /var/backups/linux-exam/*
```

恢复前停止站点写入并确认目标数据库；以下导入会覆盖同名数据库中的数据：

```bash
gunzip -c /var/backups/linux-exam/db-日期时间.sql.gz | sudo mariadb linux_exam
sudo tar -xzf /var/backups/linux-exam/uploads-日期时间.tar.gz -C /var/www/linux-exam
sudo chown -R apache:apache /var/www/linux-exam/uploads
sudo restorecon -Rv /var/www/linux-exam/uploads
```

数据库和 `uploads/` 必须使用同一时间点附近的备份，以免答卷记录与附件不匹配。

## 13. 常见故障排查

| 现象 | 检查与处理 |
|---|---|
| 页面显示数据库连接失败 | 检查 `config/config.php` 的库名、账号、密码；运行 `sudo systemctl status mariadb`；确认应用用户对 `linux_exam` 有权限。查看 `/var/log/httpd/linux-exam-error.log`。 |
| 自检提示 `pdo_mysql` 或 `mbstring` 缺失 | 安装 `php-mysqlnd`、`php-mbstring` 后执行 `sudo systemctl restart php-fpm httpd`，并检查 Web 使用的 PHP 版本与 CLI 是否一致。 |
| 上传目录不可写 | 检查 `uploads/` 所有者和权限；运行 `ls -Zd /var/www/linux-exam/uploads`，确认 SELinux 类型是 `httpd_sys_rw_content_t`；检查 AVC 日志，不要直接关闭 SELinux。 |
| 附件上传失败或超过大小 | 对照后台单附件上限、`upload_max_filesize`、`post_max_size` 和请求大小，调整后重启 PHP-FPM。查看 Apache 错误日志。 |
| PHP 源码被下载或页面显示 PHP 源码 | 立即停止对外访问，检查 `/etc/httpd/conf.d/php.conf`、PHP-FPM 服务状态和虚拟主机的 `SetHandler` 配置。 |
| 首页能开但 CSS/JS 404 | 根目录部署时将 `base_url` 留空；子目录部署时设置正确的 URL 前缀。查看浏览器开发者工具中的失败请求路径。 |
| 外部无法访问 | 检查 DNS/IP、`sudo firewall-cmd --list-all`、Apache 服务状态及上游安全组/网络 ACL。 |
| SELinux 阻止连接数据库 | 若应用通过 `127.0.0.1` TCP 连接数据库，确认已执行 `sudo setsebool -P httpd_can_network_connect_db 1`。 |

查看服务日志：

```bash
sudo journalctl -u httpd -u php-fpm -u mariadb --since "30 minutes ago" --no-pager
sudo tail -n 100 /var/log/httpd/linux-exam-error.log
```
