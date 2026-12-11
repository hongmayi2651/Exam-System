# Linux 服务器配置与管理 · 考试系统

按 OpenStack 考试系统的架构复刻的一门课考试系统。原生 PHP + MySQL，零外部依赖（无 Composer、无 CDN），机房内网可直接部署。

## 与 OpenStack 版的差异

| 项目 | OpenStack 版 | 本系统（Linux 版） |
|---|---|---|
| 数据库 | `os_exam` | `linux_exam` |
| 题型 | 单选 / **多选** / 判断 / 简答 / 实操 | 单选 / 判断 / 简答 / 实操（**去掉多选**） |
| 组卷 | 逐题勾选 | 逐题勾选 **＋ 整卷快捷组卷 ＋ 按题型批量选题（难度/章节筛选、随机抽 N 题、统一分值）** |
| 可视化试卷编辑 | — | **左侧已选题导航，右侧试卷预览；可直接加题、删题、调分和进入单题编辑** |
| 已发布试卷编辑 | 只读或需撤回 | **发布后仍可加题、删题、调分，并可单独修改本卷题干、选项、答案和评分点** |
| 实操题附件 | 只能传图片，最多 4 张 5MB | **可 Ctrl+V 粘贴截图**，**可上传任意类型附件**，默认每题 6 个 20MB |
| 阅卷附件展示 | 只显示图片缩略图 | 图片显示缩略图（点开放大），其它类型显示文件条（点击下载） |
| 导出成绩 | 9 列固定 + 每题得分 | 增加**附件数**列，便于核对谁没传附件 |
| 题库 | 47 题（5 题型） | **108 题（4 题型）**；其中实操题 18 题，每题 8 分，整套实操题合计 144 分 |
| 会话名 | `OSEXAMSID` | `LNXEXAMSID` |

## 界面

| | |
|---|---|
| ![登录](docs/screenshots/01-login.png) | ![新建考试与组卷](docs/screenshots/02-paper.png) |
| 登录页 | 新建考试 · 组卷（整卷快捷组卷 + 按题型批量选题） |
| ![答题页](docs/screenshots/03-exam.png) | ![阅卷](docs/screenshots/04-grade.png) |
| 学生答题页（含计时与答题卡） | 阅卷工作台（图片缩略图、其它附件显示为文件条） |
| ![考试看板](docs/screenshots/05-board.png) | ![题库](docs/screenshots/06-bank.png) |
| 考试看板（开考/收卷/延时/导出） | 题库管理 |


## 快速开始

```bash
# 1. 建库
mysql -u root -p < sql/install.sql

# 2. 改 config/config.php 里的数据库账号密码

# 3. 浏览器访问 install_check.php 自检

# 4. 登录 admin / Admin@123（首次登录强制改密）

# 5. 后台 → 导入题库 → 选 题库/questions.csv（108 题）
```

详细部署见 `docs/01-部署说明.md`，教师操作见 `docs/02-教师使用手册.md`，学生端说明见 `docs/03-学生须知.md`。

## 开发与迭代文档

面向后续维护和功能扩展：

- `docs/04-架构与模块说明.md`：运行结构、核心流程、模块职责、状态机与安全边界
- `docs/05-数据库字典.md`：13 张表、字段、关系、索引与数据约束
- `docs/06-接口与流程说明.md`：页面路由、AJAX 接口、考试计时和判分流程
- `docs/07-开发与迭代指南.md`：环境准备、代码规范、测试、变更清单和升级建议

## 目录

```
config/      部署时唯一需要改的文件
lib/         核心库：bootstrap / db / auth / helpers / content / grading / anti_cheat
api/         答题页接口：save / upload / delete_upload / heartbeat / submit / log
student/     学生端：我的考试 / 答题 / 交卷结果
teacher/     教师端：考试看板 / 阅卷工作台 / 导出
admin/       管理端：考试与组卷 / 题库 / 导入 / 用户与班级 / 设置
assets/      自写 CSS 与 JS
uploads/     实操题附件（exam/student/question 三层目录）
sql/         install.sql（13 张表）
题库/        questions.csv（108 题）、独立实操题 CSV + 题库说明
docs/        部署说明 / 教师手册 / 学生须知 / 界面截图
_tools/      题库生成/转换脚本、db_reset.php、e2e_test.php、edge_test.php
```

## 设计要点

- **计时权威在服务端**：以 `start_at + duration` 与 `exams.close_at` 取小者为准，前端每 20 秒心跳校时，超时由服务端收卷，改前端时间无效。
- **答案防抖自动保存**：选项即存，文本 0.7 秒防抖，失焦立即存；断线重连继续答，计时不重置。
- **交卷后学生看不到试卷也看不到成绩**：交卷页只有「交卷成功」，学生列表不显示得分列。成绩由教师统一公布。
- **主观题必须全部评完才转「已阅卷」**：只看 `grading` 记录条数，避免漏评。
- **附件安全**：文件名随机化；扩展名黑名单（php/phtml/htm/svg/xml 等）在接口层拒绝；`uploads/.htaccess` 关闭 PHP 引擎与 CGI；仅实操题可上传，且校验题目属于本人试卷。
- **组卷批量选择纯前端完成**：题库整体渲染进表单，抽题/筛选/统一分值都在浏览器里做，无需往返服务器，改完点保存一次性提交。
- **题库归档保护历史试卷**：旧题可从题库列表和新建组卷候选中隐藏，但已被考试引用的题继续保留，避免答卷、评分和截图失真。
- **试卷内容可单独覆盖**：已发布试卷的题目修改保存在 `exam_questions.content_json`，不污染共享题库；题目或分值变化后会重算已交卷考生的客观分。已有库依次执行 `sql/upgrades/v1.2-question-archive.sql`、`sql/upgrades/v1.3-exam-question-overrides.sql`、`sql/upgrades/v1.4-exam-device-and-classes.sql`。
- **终端防代考**：同一浏览器终端在同场考试只关联一名考生；切换到另一位已分配考生需教师授权口令。首次使用前由教师在考试看板设置口令；系统不预置共享口令，仅保存哈希。终端使用持久 HttpOnly Cookie 标识，清除 Cookie 或更换浏览器配置文件仍可能绕过，不等同于硬件级设备绑定。
- **开考时按班级选人**：教师在待开考看板选择一个或多个班级，所选班级的启用学生会追加到本场名单，原有逐人分配保留。
- **可视化编辑入口**：考试列表点“可视化组卷”进入左侧题目导航、右侧试卷预览的编辑界面。

## 自测

`_tools/` 下有三套脚本，用于部署后自检（需要本机有 MySQL 与 PHP CLI）：

```bash
php _tools/db_reset.php                         # 重建库并导入 install.sql
php _tools/e2e_test.php http://127.0.0.1:8899   # 76 项端到端流程
php _tools/edge_test.php http://127.0.0.1:8899  # 28 项边界与异常
```

覆盖范围：环境自检、登录与强制改密、CSV 导入、可视化组卷、本卷内容覆盖、按题型批量组卷与排号、发布开考、客观题自动判分、粘贴截图与任意附件上传（含拒绝 .php）、附件删除与重传、心跳校时、超时自动收卷、重复交卷幂等、阅卷超限截断、成绩汇总、CSV/XLS 导出、越权访问与 CSRF 防护。

> 可通过 `LX_DB_HOST`、`LX_DB_PORT`、`LX_DB_NAME`、`LX_DB_USER`、`LX_DB_PASS`、`LX_BASE_URL`、`LX_DEBUG` 环境变量覆盖配置，便于连接独立测试库。
> **注意：`e2e_test.php` / `edge_test.php` 会写入测试数据，只能在测试库上跑，不要在生产库上执行。**
