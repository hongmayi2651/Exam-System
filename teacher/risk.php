<?php
/**
 * 防作弊风险证据人工复核工作台
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
$u = require_login(array('teacher', 'admin'));

$examId = (int)get('exam_id');
$exam = $examId ? get_exam($examId) : null;
if (!$exam) {
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">考试不存在。</div>');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $flagId = (int)post('flag_id');
    $status = post('status');
    $note = trim(post('review_note'));
    if (!in_array($status, array('reviewed', 'dismissed'), true)) {
        flash('复核状态无效', 'err');
        redirect('teacher/risk.php?exam_id=' . $examId);
    }
    db_exec(
        'UPDATE anti_cheat_flags SET status=?, reviewed_by=?, reviewed_at=?, review_note=? WHERE id=? AND exam_id=?',
        array($status, $u['id'], now(), $note, $flagId, $examId)
    );
    log_event('risk_review', '风险证据复核：' . $status, $examId, null);
    flash('复核结论已保存', 'ok');
    redirect('teacher/risk.php?exam_id=' . $examId);
}

$statusFilter = get('status', 'pending');
if (!in_array($statusFilter, array('pending', 'reviewed', 'dismissed', 'all'), true)) {
    $statusFilter = 'pending';
}
$params = array($examId);
$where = 'f.exam_id = ?';
if ($statusFilter !== 'all') {
    $where .= ' AND f.status = ?';
    $params[] = $statusFilter;
}
$flags = db_all(
    "SELECT f.*, u.username, u.name,
            q.seq AS question_seq,
            COALESCE(JSON_UNQUOTE(JSON_EXTRACT(q.content_json, '$.stem')), qstem.stem) AS question_stem
       FROM anti_cheat_flags f
       JOIN users u ON u.id = f.student_id
       LEFT JOIN exam_questions q ON q.exam_id = f.exam_id AND q.question_id = f.question_id
       LEFT JOIN questions qstem ON qstem.id = f.question_id
      WHERE $where
      ORDER BY f.created_at DESC, f.id DESC",
    $params
);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>风险复核 · <?php echo h($exam['title']); ?></title>
  <link rel="stylesheet" href="<?php echo h(asset_url('assets/css/app.css')); ?>">
</head>
<body>
<div class="topbar">
  <div class="brand">风险证据复核<small><?php echo h($exam['title']); ?></small></div>
  <div class="spacer"></div>
  <a href="index.php?exam_id=<?php echo $examId; ?>">返回看板</a>
  <a href="<?php echo h(base_url('logout.php')); ?>">退出</a>
</div>

<div class="wrap">
  <?php $f = take_flash(); if ($f): ?>
    <div class="alert <?php echo h($f['type']); ?>"><?php echo h($f['msg']); ?></div>
  <?php endif; ?>

  <div class="alert info">
    风险记录只提供人工复核线索，不会自动扣分、强制交卷或判定作弊；复核结论应结合监考记录与原始附件。
  </div>

  <div class="card tight">
    <form class="inline" method="get">
      <input type="hidden" name="exam_id" value="<?php echo $examId; ?>">
      <label class="lbl" style="margin:0">状态</label>
      <select class="input" name="status" onchange="this.form.submit()">
        <option value="pending" <?php echo $statusFilter === 'pending' ? 'selected' : ''; ?>>待复核</option>
        <option value="reviewed" <?php echo $statusFilter === 'reviewed' ? 'selected' : ''; ?>>已确认</option>
        <option value="dismissed" <?php echo $statusFilter === 'dismissed' ? 'selected' : ''; ?>>已排除</option>
        <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>全部</option>
      </select>
    </form>
  </div>

  <div class="card">
    <?php if (!$flags): ?>
      <div class="muted center">当前没有符合条件的风险证据。</div>
    <?php else: ?>
      <?php foreach ($flags as $row):
          $evidence = jdec($row['evidence'], array());
          $typeName = $row['type'] === 'exact_sha1' ? '附件精确重复' : '文本相似度初筛';
      ?>
      <div class="card tight mb10">
        <div class="flex aic gap10" style="flex-wrap:wrap">
          <strong><?php echo h($row['name']); ?></strong>
          <span class="small muted"><?php echo h($row['username']); ?></span>
          <span class="badge <?php echo $row['status'] === 'pending' ? 'orange' : ($row['status'] === 'reviewed' ? 'blue' : 'gray'); ?>">
            <?php echo h($typeName); ?>
          </span>
          <span class="small muted">第 <?php echo (int)$row['question_seq']; ?> 题 · <?php echo h(fmt_dt($row['created_at'])); ?></span>
        </div>

        <?php if (!empty($row['question_stem'])): ?>
          <div class="small muted mt10">题干：<?php echo h(mb_substr($row['question_stem'], 0, 120)); ?></div>
        <?php endif; ?>

        <div class="small mt10" style="line-height:1.8">
          匹配学生：
          <?php
          $otherId = isset($evidence['matched_student_id']) ? (int)$evidence['matched_student_id'] : 0;
          $other = $otherId ? db_one('SELECT username,name FROM users WHERE id=?', array($otherId)) : null;
          echo $other ? h($other['name'] . '（' . $other['username'] . '）') : '未知';
          ?>
          <br>
          <?php if (isset($evidence['similarity'])): ?>
            相似度：<?php echo h(number_format((float)$evidence['similarity'] * 100, 2)); ?>%
            （阈值 <?php echo h(number_format((float)$evidence['threshold'] * 100, 2)); ?>%）
          <?php else: ?>
            SHA1：<?php echo h(isset($evidence['sha1']) ? $evidence['sha1'] : '—'); ?>
          <?php endif; ?>
        </div>

        <?php if ($row['status'] !== 'pending'): ?>
          <div class="alert <?php echo $row['status'] === 'reviewed' ? 'warn' : 'ok'; ?>" style="margin:10px 0 0">
            <?php echo h($row['review_note'] !== null && $row['review_note'] !== '' ? $row['review_note'] : '已复核，无备注'); ?>
          </div>
        <?php endif; ?>

        <form method="post" class="mt10">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="flag_id" value="<?php echo (int)$row['id']; ?>">
          <textarea class="input" name="review_note" rows="2" placeholder="复核说明：监考记录、附件来源、排除原因或需进一步核验的事实"><?php echo h((string)$row['review_note']); ?></textarea>
          <div class="mt10">
            <button class="btn sm" name="status" value="reviewed" type="submit">记录为需进一步核验</button>
            <button class="btn sm ghost" name="status" value="dismissed" type="submit">排除误报</button>
          </div>
        </form>
      </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>
</body>
</html>
