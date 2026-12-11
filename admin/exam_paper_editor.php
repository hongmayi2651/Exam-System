<?php
/**
 * 可视化试卷编辑器：左侧已选题目，右侧当前题预览，可编辑、调分、加题和删题。
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
$u = require_login(array('admin'));

$examId = (int)get('id');
$exam   = get_exam($examId);
if (!$exam) {
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">考试不存在。'
        . '<a href="index.php">返回后台</a></div>');
}

$editable = $exam['status'] !== 'finished';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (!$editable) {
        flash('考试已结束，试卷题目只读', 'err');
        redirect('admin/exam_paper_editor.php?id=' . $examId);
    }

    $do = post('do');

    if ($do === 'score') {
        $qid = (int)post('question_id');
        $score = (float)post('score', 1);
        if ($score <= 0) {
            $score = 1;
        }
        $target = exam_question_detail($examId, $qid);
        if (!$target) {
            flash('题目不属于本卷', 'err');
        } else {
            db_exec('UPDATE exam_questions SET score=? WHERE exam_id=? AND question_id=?',
                array($score, $examId, $qid));
            db_exec('UPDATE grading SET score=LEAST(score, ?) WHERE exam_id=? AND question_id=?',
                array($score, $examId, $qid));
            refresh_exam_scores($examId);
            db_exec('UPDATE exams SET updated_at=? WHERE id=?', array(now(), $examId));
            log_event('paper_score', '试卷快速调分：题目 #' . $qid . ' 改为 ' . fmt_num($score) . ' 分', $examId, null);
            flash('第 ' . (int)$target['seq'] . ' 题分值已改为 ' . fmt_num($score) . ' 分', 'ok');
        }
        redirect('admin/exam_paper_editor.php?id=' . $examId . '&qid=' . $qid);
    }

    if ($do === 'remove') {
        $qid = (int)post('question_id');
        $target = exam_question_detail($examId, $qid);
        if (!$target) {
            flash('题目不属于本卷', 'err');
            redirect('admin/exam_paper_editor.php?id=' . $examId);
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            db_exec('DELETE FROM exam_questions WHERE exam_id=? AND question_id=?', array($examId, $qid));
            resequence_exam_questions($examId);
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            flash('移除题目失败：' . $e->getMessage(), 'err');
            redirect('admin/exam_paper_editor.php?id=' . $examId . '&qid=' . $qid);
        }
        refresh_exam_scores($examId);
        db_exec('UPDATE exams SET updated_at=? WHERE id=?', array(now(), $examId));
        log_event('paper_remove', '可视化编辑移除题目 #' . $qid, $examId, null);
        flash('已从本试卷移除该题，题库原题不受影响', 'ok');
        redirect('admin/exam_paper_editor.php?id=' . $examId);
    }

    if ($do === 'add') {
        $ids = isset($_POST['add_ids']) && is_array($_POST['add_ids']) ? $_POST['add_ids'] : array();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        if (!$ids) {
            flash('请先勾选要添加的题目', 'err');
            redirect('admin/exam_paper_editor.php?id=' . $examId);
        }

        $in = implode(',', $ids);
        $candidates = db_all(
            "SELECT id, type, default_score
               FROM questions
              WHERE archived_at IS NULL AND id IN ($in)
              ORDER BY FIELD(type,'single','judge','short','practical'), id ASC"
        );
        $added = 0;
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($candidates as $q) {
                $exists = db_val('SELECT id FROM exam_questions WHERE exam_id=? AND question_id=?',
                    array($examId, (int)$q['id']));
                if ($exists) {
                    continue;
                }
                $score = (float)$q['default_score'];
                if ($score <= 0) {
                    $score = 1;
                }
                $nextSeq = (int)db_val('SELECT COALESCE(MAX(seq),0)+1 FROM exam_questions WHERE exam_id=?',
                    array($examId), 1);
                db_insert('INSERT INTO exam_questions (exam_id, question_id, section, seq, score, content_json)
                           VALUES (?,?,?,?,?,NULL)',
                    array($examId, (int)$q['id'], $q['type'], $nextSeq, $score));
                $added++;
            }
            resequence_exam_questions($examId);
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            flash('添加题目失败：' . $e->getMessage(), 'err');
            redirect('admin/exam_paper_editor.php?id=' . $examId);
        }
        refresh_exam_scores($examId);
        db_exec('UPDATE exams SET updated_at=? WHERE id=?', array(now(), $examId));
        log_event('paper_add', '可视化编辑添加题目 ' . $added . ' 道', $examId, null);
        flash($added ? '已添加 ' . $added . ' 道题' : '所选题目都已经在本卷中', $added ? 'ok' : 'warn');
        $firstId = $candidates ? (int)$candidates[0]['id'] : 0;
        redirect('admin/exam_paper_editor.php?id=' . $examId . ($firstId ? '&qid=' . $firstId : ''));
    }
}

$questions = exam_questions($examId);
$qid = (int)get('qid');
$current = null;
foreach ($questions as $q) {
    if ((int)$q['id'] === $qid) {
        $current = $q;
        break;
    }
}
if (!$current && $questions) {
    $current = $questions[0];
    $qid = (int)$current['id'];
}

$groups = array();
foreach (type_list() as $t) {
    $groups[$t] = array('items' => array(), 'score' => 0);
}
$totalScore = 0;
foreach ($questions as $q) {
    $t = $q['type'];
    if (!isset($groups[$t])) {
        continue;
    }
    $groups[$t]['items'][] = $q;
    $groups[$t]['score'] += (float)$q['exam_score'];
    $totalScore += (float)$q['exam_score'];
}

$candidates = array();
foreach (type_list() as $t) {
    $candidates[$t] = db_all(
        "SELECT q.id, q.type, q.chapter, q.topic, q.stem, q.default_score
           FROM questions q
          WHERE q.archived_at IS NULL
            AND q.type = ?
            AND NOT EXISTS (
                SELECT 1 FROM exam_questions eq
                 WHERE eq.exam_id = ? AND eq.question_id = q.id
            )
          ORDER BY q.chapter ASC, q.id ASC",
        array($t, $examId)
    );
}

$statusMap = array(
    'draft'   => array('未发布', 'gray'),
    'ready'   => array('待开考', 'orange'),
    'running' => array('考试中', 'green'),
    'finished'=> array('已结束', 'gray'),
);
$difficultyMap = array(1 => '易', 2 => '中', 3 => '难');
$sectionTitles = section_titles();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>可视化试卷编辑 · <?php echo h($exam['title']); ?></title>
<link rel="stylesheet" href="<?php echo h(asset_url('assets/css/app.css')); ?>">
</head>
<body>
<header class="topbar">
  <h1 class="brand">可视化试卷编辑<small><?php echo h($exam['title']); ?></small></h1>
  <div class="spacer"></div>
  <span class="badge <?php echo h($statusMap[$exam['status']][1]); ?>"><?php echo h($statusMap[$exam['status']][0]); ?></span>
  <a href="exam_edit.php?id=<?php echo $examId; ?>">基础设置 / 考生 / 发布</a>
  <a href="index.php">返回后台</a>
</header>

<main class="paper-editor-wrap">
  <?php $fl = take_flash(); if ($fl): ?>
    <div class="alert <?php echo h($fl['type']); ?>" style="margin:0 0 14px"><?php echo h($fl['msg']); ?></div>
  <?php endif; ?>

  <?php if ($exam['status'] === 'running'): ?>
    <div class="alert warn" style="margin:0 0 14px">
      考试正在进行中。增删题、改内容或改分会立即影响后续刷新；已交卷考生会按新卷重新计算客观分和总分状态。
    </div>
  <?php elseif ($exam['status'] === 'finished'): ?>
    <div class="alert info" style="margin:0 0 14px">考试已结束，本页仅供查看，不能继续修改。</div>
  <?php endif; ?>

  <div class="paper-editor">
    <aside class="paper-side">
      <div class="paper-side-head">
        <div class="paper-side-title"><?php echo h($exam['title']); ?></div>
        <div class="paper-side-summary">题量 <b><?php echo count($questions); ?></b>，总分 <b><?php echo fmt_num($totalScore); ?></b></div>
        <?php if ($editable): ?>
          <div class="paper-side-tools">
            <button class="btn sm" type="button" id="btnAddQuestion">+ 添加题目</button>
            <a class="btn sm ghost" href="exam_edit.php?id=<?php echo $examId; ?>">试卷设置</a>
          </div>
        <?php endif; ?>
      </div>

      <div class="paper-side-search">
        <input class="input sm" id="sidebarSearch" placeholder="搜索已选题目">
      </div>

      <div class="paper-side-list">
        <?php if (!$questions): ?>
          <div class="paper-side-empty">这张试卷还没有题目</div>
        <?php endif; ?>
        <?php foreach (type_list() as $t): ?>
          <?php if (!$groups[$t]['items']) continue; ?>
          <section class="paper-side-group" data-group-type="<?php echo $t; ?>">
            <div class="paper-side-group-head">
              <strong><?php echo h($sectionTitles[$t]); ?></strong>
              <span>共 <?php echo count($groups[$t]['items']); ?> 题，<?php echo fmt_num($groups[$t]['score']); ?> 分</span>
            </div>
            <?php foreach ($groups[$t]['items'] as $q): ?>
              <a class="paper-side-q <?php echo (int)$q['id'] === $qid ? 'active' : ''; ?>"
                 data-text="<?php echo h(mb_strtolower($q['stem'] . ' ' . $q['topic'] . ' ' . $q['chapter'])); ?>"
                 href="exam_paper_editor.php?id=<?php echo $examId; ?>&qid=<?php echo (int)$q['id']; ?>">
                <span class="paper-side-qno"><?php echo (int)$q['seq']; ?></span>
                <span class="paper-side-qscore"><?php echo fmt_num($q['exam_score']); ?>分</span>
                <span class="paper-side-qstem"><?php echo h(mb_substr(trim(preg_replace('/\s+/u', ' ', $q['stem'])), 0, 56)); ?></span>
                <?php if (!empty($q['is_customized'])): ?><i title="本卷已修改">●</i><?php endif; ?>
              </a>
            <?php endforeach; ?>
          </section>
        <?php endforeach; ?>
      </div>
    </aside>

    <section class="paper-preview-area" aria-label="当前题目预览">
      <?php if ($current): ?>
        <article class="paper-preview">
          <div class="paper-preview-actions">
            <?php if ($editable): ?>
              <a class="paper-edit-btn" href="exam_question_edit.php?exam_id=<?php echo $examId; ?>&question_id=<?php echo $qid; ?>">编辑</a>
              <form method="post" onsubmit="return confirm('确定从本试卷移除这道题？题库原题不会删除。')">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="do" value="remove">
                <input type="hidden" name="question_id" value="<?php echo $qid; ?>">
                <button class="btn sm danger" type="submit">移除</button>
              </form>
            <?php endif; ?>
          </div>

          <div class="paper-question-meta">
            <strong>第 <?php echo (int)$current['seq']; ?> 题</strong>
            <span><?php echo h(type_label($current['type'])); ?></span>
            <span><?php echo fmt_num($current['exam_score']); ?> 分</span>
            <span>难度：<?php echo h(isset($difficultyMap[(int)$current['difficulty']]) ? $difficultyMap[(int)$current['difficulty']] : '中'); ?></span>
            <?php if (!empty($current['is_customized'])): ?><span class="badge orange">本卷已修改</span><?php endif; ?>
          </div>

          <div class="paper-stem"><?php echo h($current['stem']); ?></div>

          <?php if ($current['type'] === 'single'): ?>
            <?php
              $correctK = strtoupper(trim((string)$current['answer']));
              $options = is_array($current['options']) ? $current['options'] : array();
            ?>
            <div class="paper-options">
              <?php foreach ($options as $op):
                  $isCorrect = strtoupper($op['k']) === $correctK;
              ?>
                <div class="paper-option <?php echo $isCorrect ? 'correct' : ''; ?>">
                  <span class="paper-option-k"><?php echo h($op['k']); ?></span>
                  <span class="paper-option-t"><?php echo h($op['t']); ?></span>
                  <?php if ($isCorrect): ?><span class="paper-option-answer">正确答案</span><?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php elseif ($current['type'] === 'judge'): ?>
            <div class="paper-options">
              <?php foreach (array('T' => '正确 √', 'F' => '错误 ×') as $key => $label): ?>
                <div class="paper-option <?php echo $current['answer'] === $key ? 'correct' : ''; ?>">
                  <span class="paper-option-k"><?php echo $key === 'T' ? '√' : '×'; ?></span>
                  <span class="paper-option-t"><?php echo $label; ?></span>
                  <?php if ($current['answer'] === $key): ?><span class="paper-option-answer">正确答案</span><?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php elseif ($current['type'] === 'short'): ?>
            <div class="paper-subjective-box">
              <div class="paper-label">参考答案</div>
              <div class="pre"><?php echo h($current['ref_answer'] ? $current['ref_answer'] : '（未填写）'); ?></div>
            </div>
          <?php else: ?>
            <?php if ($current['pract_steps']): ?>
              <div class="paper-subjective-box">
                <div class="paper-label">实操任务要求</div>
                <div class="pre"><?php echo h($current['pract_steps']); ?></div>
              </div>
            <?php endif; ?>
            <?php if ($current['pract_shots']): ?>
              <div class="paper-subjective-box">
                <div class="paper-label">需提交的截图 / 附件</div>
                <div class="paper-shot-list">
                  <?php foreach ($current['pract_shots'] as $shot): ?>
                    <span><?php echo h($shot['no']); ?> <?php echo h($shot['desc']); ?></span>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>
            <?php if ($current['ref_answer']): ?>
              <details class="paper-details">
                <summary>查看参考答案</summary>
                <div class="pre"><?php echo h($current['ref_answer']); ?></div>
              </details>
            <?php endif; ?>
          <?php endif; ?>

          <?php if (is_subjective($current['type']) && $current['rubric']): ?>
            <div class="paper-rubric">
              <div class="paper-label">评分点</div>
              <?php foreach ($current['rubric'] as $item): ?>
                <div class="paper-rubric-row">
                  <span><?php echo h($item['item']); ?></span>
                  <b><?php echo fmt_num($item['score']); ?> 分</b>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <div class="paper-meta-grid">
            <?php if ($current['type'] === 'single' || $current['type'] === 'judge'): ?>
              <div><span>正确答案</span><b><?php echo h($current['answer'] === 'T' ? '正确' : ($current['answer'] === 'F' ? '错误' : $current['answer'])); ?></b></div>
            <?php endif; ?>
            <div><span>答案解析</span><b><?php echo h($current['analysis'] ? $current['analysis'] : '—'); ?></b></div>
            <div><span>知识点</span><b><?php echo h(trim($current['chapter'] . ' / ' . $current['topic'], ' /')); ?></b></div>
          </div>

          <?php if ($editable): ?>
            <form method="post" class="paper-score-form">
              <?php echo csrf_field(); ?>
              <input type="hidden" name="do" value="score">
              <input type="hidden" name="question_id" value="<?php echo $qid; ?>">
              <label>本题分值</label>
              <input class="input sm" type="number" name="score" min="0.5" step="0.5" value="<?php echo fmt_num($current['exam_score']); ?>">
              <span>分</span>
              <button class="btn sm ghost" type="submit">保存分值</button>
            </form>
          <?php endif; ?>
        </article>
      <?php else: ?>
        <div class="paper-preview paper-empty">
          <h2>试卷还没有题目</h2>
          <p>从左侧“添加题目”选择题库中的题目开始组卷。</p>
          <?php if ($editable): ?>
            <button class="btn" type="button" id="btnAddQuestionEmpty">+ 添加题目</button>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </section>
  </div>
</main>

<?php if ($editable): ?>
<div class="paper-add-mask" id="addQuestionModal">
  <div class="paper-add-panel">
    <div class="paper-add-head">
      <div>
        <h3>添加题目</h3>
        <div class="small muted">勾选后可一次添加多题，默认分值取自题库。</div>
      </div>
      <button class="btn sm ghost" type="button" id="btnCloseAdd">关闭</button>
    </div>
    <div class="paper-add-filters">
      <select class="input sm" id="addTypeFilter">
        <option value="">全部题型</option>
        <?php foreach (type_list() as $t): ?><option value="<?php echo $t; ?>"><?php echo h(type_label($t)); ?></option><?php endforeach; ?>
      </select>
      <input class="input sm" id="addSearch" placeholder="搜索题干、章节或考点">
      <span class="small muted" id="addSelectedCount">已选 0 题</span>
    </div>
    <form method="post" class="paper-add-form">
      <?php echo csrf_field(); ?>
      <input type="hidden" name="do" value="add">
      <div class="paper-add-list">
        <?php foreach (type_list() as $t): ?>
          <?php if (!$candidates[$t]) continue; ?>
          <section class="paper-add-group" data-type="<?php echo $t; ?>">
            <h4><?php echo h(type_label($t)); ?> <span>（<?php echo count($candidates[$t]); ?> 题）</span></h4>
            <?php foreach ($candidates[$t] as $q): ?>
              <label class="paper-add-row"
                     data-text="<?php echo h(mb_strtolower($q['stem'] . ' ' . $q['topic'] . ' ' . $q['chapter'])); ?>">
                <input type="checkbox" name="add_ids[]" value="<?php echo (int)$q['id']; ?>">
                <span class="badge blue"><?php echo h(type_label($q['type'])); ?></span>
                <span class="paper-add-stem">
                  <b><?php echo h(mb_substr(trim(preg_replace('/\s+/u', ' ', $q['stem'])), 0, 72)); ?></b>
                  <small><?php echo h($q['chapter']); ?> · <?php echo h($q['topic']); ?></small>
                </span>
                <span class="paper-add-score"><?php echo fmt_num($q['default_score']); ?> 分</span>
              </label>
            <?php endforeach; ?>
          </section>
        <?php endforeach; ?>
        <?php if (!array_filter($candidates)): ?>
          <div class="paper-side-empty">题库中已没有可添加的题目。</div>
        <?php endif; ?>
      </div>
      <div class="paper-add-foot">
        <button class="btn" type="submit">添加所选题目</button>
        <button class="btn ghost" type="button" id="btnCancelAdd">取消</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
(function () {
  'use strict';
  var sideSearch = document.getElementById('sidebarSearch');
  if (sideSearch) {
    sideSearch.addEventListener('input', function () {
      var kw = this.value.trim().toLowerCase();
      Array.prototype.forEach.call(document.querySelectorAll('.paper-side-q'), function (a) {
        a.style.display = !kw || a.getAttribute('data-text').indexOf(kw) >= 0 ? '' : 'none';
      });
      Array.prototype.forEach.call(document.querySelectorAll('.paper-side-group'), function (group) {
        var visible = group.querySelectorAll('.paper-side-q:not([style*="display: none"])').length;
        group.style.display = visible ? '' : 'none';
      });
    });
  }

  var modal = document.getElementById('addQuestionModal');
  function openAdd() { if (modal) modal.classList.add('show'); }
  function closeAdd() { if (modal) modal.classList.remove('show'); }
  ['btnAddQuestion', 'btnAddQuestionEmpty'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.addEventListener('click', openAdd);
  });
  ['btnCloseAdd', 'btnCancelAdd'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.addEventListener('click', closeAdd);
  });
  if (modal) {
    modal.addEventListener('click', function (e) { if (e.target === modal) closeAdd(); });
  }

  var addType = document.getElementById('addTypeFilter');
  var addSearch = document.getElementById('addSearch');
  function filterAdd() {
    if (!modal) return;
    var type = addType ? addType.value : '';
    var kw = addSearch ? addSearch.value.trim().toLowerCase() : '';
    Array.prototype.forEach.call(modal.querySelectorAll('.paper-add-group'), function (group) {
      var typeOk = !type || group.getAttribute('data-type') === type;
      var visible = 0;
      Array.prototype.forEach.call(group.querySelectorAll('.paper-add-row'), function (row) {
        var show = typeOk && (!kw || row.getAttribute('data-text').indexOf(kw) >= 0);
        row.style.display = show ? '' : 'none';
        if (show) visible++;
      });
      group.style.display = visible ? '' : 'none';
    });
  }
  if (addType) addType.addEventListener('change', filterAdd);
  if (addSearch) addSearch.addEventListener('input', filterAdd);

  if (modal) {
    var countEl = document.getElementById('addSelectedCount');
    modal.addEventListener('change', function (e) {
      if (e.target.name === 'add_ids[]' && countEl) {
        countEl.textContent = '已选 ' + modal.querySelectorAll('input[name="add_ids[]"]:checked').length + ' 题';
      }
    });
  }
})();
</script>
</body>
</html>
