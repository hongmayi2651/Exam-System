<?php
/**
 * 只读环境自检
 * 部署完成后先访问这个页面。
 */
define('APP_ROOT', __DIR__);
$CONFIG = require APP_ROOT . '/config/config.php';
date_default_timezone_set($CONFIG['site']['timezone']);

$checks = array();
$fatal  = false;

// PHP 版本
$phpOk = version_compare(PHP_VERSION, '7.0.0', '>=');
$checks[] = array('PHP 版本', PHP_VERSION, $phpOk, '需要 7.0 及以上，推荐 7.4 / 8.0 / 8.1 / 8.2');
if (!$phpOk) { $fatal = true; }

// 扩展
foreach (array('pdo_mysql' => 'PDO MySQL 扩展', 'mbstring' => 'mbstring 扩展',
               'fileinfo' => 'fileinfo 扩展（识别上传文件真实类型，建议）') as $ext => $label) {
    $ok = extension_loaded($ext);
    $optional = ($ext === 'fileinfo');
    $checks[] = array($label, $ok ? '已安装' : '未安装', $ok || $optional, $optional ? '可选，不影响主流程' : '必须安装');
    if (!$ok && !$optional) { $fatal = true; }
}

// 上传目录
$upDir = APP_ROOT . '/uploads';
if (!is_dir($upDir)) {
    @mkdir($upDir, 0777, true);
}
$writable = is_dir($upDir) && is_writable($upDir);
$checks[] = array('uploads 目录可写', $writable ? '是' : '否', $writable, '实操题附件上传依赖此目录');
if (!$writable) { $fatal = true; }

// 数据库
$dbOk = false;
$dbMsg = '';
$tables = array();
try {
    $c = $CONFIG['db'];
    $dsn = 'mysql:host=' . $c['host'] . ';port=' . $c['port'] . ';dbname=' . $c['name'] . ';charset=' . $c['charset'];
    $pdo = new PDO($dsn, $c['user'], $c['pass'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $dbOk = true;
    $dbMsg = '连接成功';
    $rows = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $tables = $rows;
} catch (Exception $e) {
    $dbMsg = $e->getMessage();
}
$checks[] = array('数据库连接', $dbMsg, $dbOk, '库名 ' . $CONFIG['db']['name'] . '，请先导入 sql/install.sql');
if (!$dbOk) { $fatal = true; }

$needTables = array('classes','users','questions','exams','exam_questions','exam_students','exam_device_locks','answers','uploads','grading','anti_cheat_flags','logs','settings');
$missing = $dbOk ? array_diff($needTables, $tables) : $needTables;
$checks[] = array('数据表完整性', empty($missing) ? '13 张表齐全' : ('缺少：' . implode(',', $missing)), empty($missing), '缺少请执行对应数据库升级脚本或导入 sql/install.sql');
if (!empty($missing)) { $fatal = true; }

// php.ini 上传上限提示
$iniUp = ini_get('upload_max_filesize');
$iniPost = ini_get('post_max_size');
$checks[] = array('php.ini 上传上限', $iniUp . ' / post ' . $iniPost, true,
    '实操题附件单文件上限受这里约束；系统设置里填的数不能超过 php.ini 的值');

?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<title>环境自检 · Linux 考试系统</title>
<style>
body{font:14px/1.7 "Microsoft YaHei","PingFang SC",sans-serif;background:#f4f6fa;color:#1f2430;margin:0;padding:32px}
.box{max-width:860px;margin:0 auto;background:#fff;border-radius:10px;box-shadow:0 2px 16px rgba(20,40,80,.08);padding:28px 32px}
h1{font-size:20px;margin:0 0 6px}
.sub{color:#6b7280;font-size:13px;margin-bottom:20px}
table{width:100%;border-collapse:collapse;margin-bottom:18px}
th,td{padding:9px 10px;border-bottom:1px solid #eef1f6;text-align:left;font-size:13px;vertical-align:top}
th{background:#f8fafc;font-weight:600;color:#374151;width:180px}
.ok{color:#12805c;font-weight:600}
.bad{color:#c0392b;font-weight:600}
.tip{color:#8a94a6;font-size:12px}
.btn{display:inline-block;padding:9px 20px;background:#1e4fa8;color:#fff;border-radius:6px;text-decoration:none;font-size:14px}
.btn.gray{background:#6b7280}
.msg{background:#e8f7f0;border-left:4px solid #12805c;padding:10px 14px;border-radius:4px;margin-bottom:16px;font-size:13px}
.warn{background:#fdf3e7;border-left:4px solid #d98324;padding:10px 14px;border-radius:4px;margin-bottom:16px;font-size:13px}
code{background:#f0f3f8;padding:1px 5px;border-radius:3px;font-family:Consolas,monospace}
</style>
</head>
<body>
<div class="box">
  <h1>环境自检</h1>
  <div class="sub">Linux 服务器配置与管理考试系统 · 部署后先跑一遍这个页面</div>

  <table>
    <?php foreach ($checks as $c): ?>
    <tr>
      <th><?php echo htmlspecialchars($c[0]); ?></th>
      <td>
        <span class="<?php echo $c[2] ? 'ok' : 'bad'; ?>"><?php echo $c[2] ? '✔ ' : '✘ '; ?><?php echo htmlspecialchars($c[1]); ?></span>
        <div class="tip"><?php echo htmlspecialchars($c[3]); ?></div>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>

  <?php if (!$fatal): ?>
    <div class="warn">
      检查全部通过，可以直接登录。初始账号密码由 <code>sql/install.sql</code> 提供，首次登录会要求改密码。<br>
      本页面为只读检查，不会重置密码或修改任何数据。
    </div>
    <a class="btn" href="index.php">进入登录页</a>
  <?php else: ?>
    <div class="warn">上面有未通过的检查项，请先按提示修复再继续。</div>
  <?php endif; ?>

  <p class="tip" style="margin-top:22px">
    正式开考前请：① 修改 <code>config/config.php</code> 中 <code>debug</code> 为 <code>false</code>；
    ② 登录后台把 admin / teacher 密码改掉；③ 删除本文件 <code>install_check.php</code>。
  </p>
</div>
</body>
</html>
