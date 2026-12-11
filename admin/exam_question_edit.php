<?php
/**
 * 编辑某场考试中的单道题（只影响本卷，不修改共享题库）。
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
$u = require_login(array('admin'));

$examId = (int)get('exam_id');
$qid    = (int)get('question_id');
$exam   = get_exam($examId);
if (!$exam) {
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">考试不存在。<a href="index.php">返回后台</a></div>');
}

$eq = exam_question_detail($examId, $qid);
if (!$eq) {
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">该题不在本场考试中。'
        . '<a href="exam_paper_editor.php?id=' . $examId . '">返回试卷编辑</a></div>');
}

$editable = $exam['status'] !== 'finished';
$statusMap = array(
    'draft'    => '未发布',
    'ready'    => '待开考',
    'running'  => '考试中',
    'finished' => '已结束',
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$editable) {
        flash('考试已结束，试卷题目只读', 'err');
        redirect('admin/exam_question_edit.php?exam_id=' . $examId . '&question_id=' . $qid);
    }

    $do = post('do');
    if ($do === 'delete') {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            db_exec('DELETE FROM exam_questions WHERE exam_id=? AND question_id=?', array($examId, $qid));
            resequence_exam_questions($examId);
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            flash('移除题目失败：' . $e->getMessage(), 'err');
            redirect('admin/exam_question_edit.php?exam_id=' . $examId . '&question_id=' . $qid);
        }
        refresh_exam_scores($examId);
        db_exec('UPDATE exams SET updated_at=? WHERE id=?', array(now(), $examId));
        log_event('question_delete', '从试卷移除题目 #' . $qid, $examId, null);
        flash('已从本试卷移除该题，题库原题不受影响', 'ok');
        redirect('admin/exam_paper_editor.php?id=' . $examId);
    }

    if ($do === 'reset') {
        db_exec('UPDATE exam_questions SET content_json=NULL WHERE exam_id=? AND question_id=?', array($examId, $qid));
        refresh_exam_scores($examId);
        db_exec('UPDATE exams SET updated_at=? WHERE id=?', array(now(), $examId));
        log_event('question_reset', '恢复试卷题目 #' . $qid . ' 题库原文', $examId, null);
        flash('已恢复题库原题（本卷分值保留）', 'ok');
        redirect('admin/exam_question_edit.php?exam_id=' . $examId . '&question_id=' . $qid);
    }

    if ($do === 'save') {
        $type        = $eq['type'];
        $chapter     = mb_substr(post('chapter'), 0, 50);
        $topic       = mb_substr(post('topic'), 0, 50);
        $difficulty  = max(1, min(3, (int)post('difficulty', 2)));
        $stem        = trim(post('stem'));
        $analysis    = mb_substr(post('analysis'), 0, 10000);
        $refAnswer   = mb_substr(post('ref_answer'), 0, 30000);
        $practSteps  = mb_substr(post('pract_steps'), 0, 30000);
        $score       = (float)post('score', 1);
        if ($score <= 0) {
            $score = 1;
        }
        if ($stem === '') {
            flash('题干不能为空', 'err');
            redirect('admin/exam_question_edit.php?exam_id=' . $examId . '&question_id=' . $qid);
        }

        $options = null;
        $answer  = null;
        $rubric  = null;
        $shots   = null;

        if ($type === 'single') {
            $options = text_to_options(post('options_text'));
            if (count($options) < 2) {
                flash('单选题至少需要两个选项', 'err');
                redirect('admin/exam_question_edit.php?exam_id=' . $examId . '&question_id=' . $qid);
            }
            $answer = norm_choice(post('answer_text'));
            $keys = array_map(function ($op) { return $op['k']; }, $options);
            if ($answer === '' || !in_array($answer, $keys, true)) {
                flash('正确答案必须对应一个现有选项', 'err');
                redirect('admin/exam_question_edit.php?exam_id=' . $examId . '&question_id=' . $qid);
            }
        } elseif ($type === 'judge') {
            $answer = norm_judge(post('answer_judge'));
        }

        if (is_subjective($type)) {
            $rubric = text_to_rubric(post('rubric_text'));
        }
        if ($type === 'practical') {
            $shots = text_to_shots(post('shots_text'));
        }

        $content = array(
            'chapter'     => $chapter,
            'topic'       => $topic,
            'difficulty'  => $difficulty,
            'stem'        => $stem,
            'options'     => $options,
            'answer'      => $answer,
            'analysis'    => $analysis,
            'ref_answer'  => $refAnswer,
            'rubric'      => $rubric,
            'pract_steps' => $practSteps,
            'pract_shots' => $shots,
            'edited_at'   => now(),
            'edited_by'   => (int)$u['id'],
        );

        db_exec('UPDATE exam_questions SET score=?, content_json=? WHERE exam_id=? AND question_id=?',
            array($score, json_encode($content, JSON_UNESCAPED_UNICODE), $examId, $qid));
        // 主观题分值调低后，已有评分不得超过新的本题满分。
        db_exec('UPDATE grading SET score = LEAST(score, ?) WHERE exam_id = ? AND question_id = ?',
            array($score, $examId, $qid));
        refresh_exam_scores($examId);
        db_exec('UPDATE exams SET updated_at=? WHERE id=?', array(now(), $examId));
        log_event('question_edit', '编辑试卷题目 #' . $qid . '，分值 ' . fmt_num($score), $examId, null);
        flash('本卷题目已保存，题库原题未被修改', 'ok');

        if (post('return') === '1') {
            redirect('admin/exam_paper_editor.php?id=' . $examId . '&qid=' . $qid);
        }
        redirect('admin/exam_question_edit.php?exam_id=' . $examId . '&question_id=' . $qid);
    }
}

$optionsText = options_to_text($eq['options']);
$rubricText  = rubric_to_text($eq['rubric']);
$shotsText   = shots_to_text($eq['pract_shots']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>编辑试卷题目 · <?php echo h($exam['title']); ?></title>
<link rel="stylesheet" href="<?php echo h(asset_url('assets/css/app.css')); ?>">
</head>
<body>
<div class="topbar">
  <div class="brand">编辑试卷题目<small><?php echo h($exam['title']); ?></small></div>
  <div class="spacer"></div>
  <span class="who">第 <?php echo (int)$eq['seq']; ?> 题 · 题库 #<?php echo $qid; ?></span>
  <a href="exam_paper_editor.php?id=<?php echo $examId; ?>&qid=<?php echo $qid; ?>">返回试卷编辑</a>
  <a href="index.php">返回后台</a>
</div>

<div class="wrap">
  <?php $fl = take_flash(); if ($fl): ?>
    <div class="alert <?php echo h($fl['type']); ?>"><?php echo h($fl['msg']); ?></div>
  <?php endif; ?>

  <div class="alert <?php echo $eq['is_customized'] ? 'ok' : 'info'; ?>">
    当前题目：<?php echo h(type_label($eq['type'])); ?>。
    <?php echo $eq['is_customized'] ? '本卷内容已单独修改，题库原文未变。' : '当前沿用题库原文。'; ?>
    考试状态：<?php echo h(isset($statusMap[$exam['status']]) ? $statusMap[$exam['status']] : $exam['status']); ?>。
    本页保存只影响这场考试。
  </div>

  <?php if (!$editable): ?>
    <div class="alert warn">考试已结束，题目内容只读。</div>
  <?php elseif ($exam['status'] === 'running'): ?>
    <div class="alert warn">考试正在进行中。修改会立即影响尚未交卷考生，已交卷客观题会重新判分；建议仅在确有错误时修改。</div>
  <?php endif; ?>

  <div class="card">
    <h2>本卷题目内容</h2>
    <form method="post">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="do" value="save">

      <div class="flex gap16" style="flex-wrap:wrap">
        <div class="form-row" style="width:150px">
          <label class="lbl">题型</label>
          <input class="input" value="<?php echo h(type_label($eq['type'])); ?>" disabled>
        </div>
        <div class="form-row" style="width:150px">
          <label class="lbl">章节 / 项目</label>
          <input class="input" name="chapter" value="<?php echo h($eq['chapter']); ?>" <?php echo $editable ? '' : 'disabled'; ?>>
        </div>
        <div class="form-row" style="width:190px">
          <label class="lbl">考点</label>
          <input class="input" name="topic" value="<?php echo h($eq['topic']); ?>" <?php echo $editable ? '' : 'disabled'; ?>>
        </div>
        <div class="form-row" style="width:110px">
          <label class="lbl">难度</label>
          <select class="input" name="difficulty" <?php echo $editable ? '' : 'disabled'; ?>>
            <?php foreach (array(1 => '易', 2 => '中', 3 => '难') as $k => $label): ?>
              <option value="<?php echo $k; ?>" <?php echo (int)$eq['difficulty'] === $k ? 'selected' : ''; ?>><?php echo $label; ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-row" style="width:120px">
          <label class="lbl">本卷分值</label>
          <input class="input" type="number" min="0.5" step="0.5" name="score"
                 value="<?php echo fmt_num($eq['exam_score']); ?>" <?php echo $editable ? '' : 'disabled'; ?>>
        </div>
      </div>

      <div class="form-row">
        <label class="lbl">题干</label>
        <textarea class="input" name="stem" rows="5" required <?php echo $editable ? '' : 'disabled'; ?>><?php echo h($eq['stem']); ?></textarea>
      </div>

      <?php if ($eq['type'] === 'single'): ?>
        <div class="form-row">
          <label class="lbl">选项（每行一个，自动编号 A、B、C、D）</label>
          <textarea class="input" name="options_text" rows="6" <?php echo $editable ? '' : 'disabled'; ?>><?php echo h($optionsText); ?></textarea>
        </div>
        <div class="form-row" style="width:180px">
          <label class="lbl">正确答案</label>
          <input class="input" name="answer_text" value="<?php echo h($eq['answer']); ?>" <?php echo $editable ? '' : 'disabled'; ?>>
        </div>
      <?php elseif ($eq['type'] === 'judge'): ?>
        <div class="form-row" style="width:180px">
          <label class="lbl">正确答案</label>
          <select class="input" name="answer_judge" <?php echo $editable ? '' : 'disabled'; ?>>
            <option value="T" <?php echo $eq['answer'] === 'T' ? 'selected' : ''; ?>>正确 √</option>
            <option value="F" <?php echo $eq['answer'] === 'F' ? 'selected' : ''; ?>>错误 ×</option>
          </select>
        </div>
      <?php endif; ?>

      <div class="form-row">
        <label class="lbl">解析（选填）</label>
        <textarea class="input" name="analysis" rows="3" <?php echo $editable ? '' : 'disabled'; ?>><?php echo h($eq['analysis']); ?></textarea>
      </div>

      <?php if (is_subjective($eq['type'])): ?>
        <div class="form-row">
          <label class="lbl">参考答案</label>
          <textarea class="input" name="ref_answer" rows="6" <?php echo $editable ? '' : 'disabled'; ?>><?php echo h($eq['ref_answer']); ?></textarea>
        </div>
        <div class="form-row">
          <label class="lbl">评分点（每行：<code>要点 | 分值</code>）</label>
          <textarea class="input" name="rubric_text" rows="6" <?php echo $editable ? '' : 'disabled'; ?>><?php echo h($rubricText); ?></textarea>
        </div>
      <?php endif; ?>

      <?php if ($eq['type'] === 'practical'): ?>
        <div class="form-row">
          <label class="lbl">实操任务要求</label>
          <textarea class="input" name="pract_steps" rows="7" <?php echo $editable ? '' : 'disabled'; ?>><?php echo h($eq['pract_steps']); ?></textarea>
        </div>
        <div class="form-row">
          <label class="lbl">需提交的截图 / 附件清单</label>
          <textarea class="input" name="shots_text" rows="5" <?php echo $editable ? '' : 'disabled'; ?>><?php echo h($shotsText); ?></textarea>
        </div>
      <?php endif; ?>

      <?php if ($editable): ?>
        <button class="btn" type="submit">保存本卷修改</button>
        <button class="btn ghost" type="submit" name="return" value="1">保存并返回试卷</button>
      <?php endif; ?>
      <a class="btn ghost" href="exam_paper_editor.php?id=<?php echo $examId; ?>&qid=<?php echo $qid; ?>">返回试卷</a>
    </form>
  </div>

  <?php if ($editable): ?>
    <div class="card tight flex aic gap10" style="flex-wrap:wrap">
      <?php if ($eq['is_customized']): ?>
        <form method="post" style="display:inline" onsubmit="return confirm('恢复为题库原文？本卷分值会保留。')">
          <?php echo csrf_field(); ?>
          <input type="hidden" name="do" value="reset">
          <button class="btn ghost" type="submit">恢复题库原文</button>
        </form>
      <?php endif; ?>
      <form method="post" style="display:inline;margin-left:auto" onsubmit="return confirm('从本试卷移除这道题？题库原题不会删除。')">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="do" value="delete">
        <button class="btn danger" type="submit">从本试卷移除</button>
      </form>
    </div>
  <?php endif; ?>
</div>
</body>
</html>
