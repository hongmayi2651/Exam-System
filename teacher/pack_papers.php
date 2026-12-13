<?php
/**
 * Pack all submitted/graded student papers into one downloadable ZIP.
 * Each paper is a single HTML file with base64-embedded screenshots and
 * inlined CSS, plus a score CSV and a README.
 * pack_papers.php?exam_id=1
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
require dirname(__DIR__) . '/lib/paper_render.php';
$u = require_login(array('teacher', 'admin'));

$examId = (int)get('exam_id');
$exam   = get_exam($examId);
if (!$exam) {
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">考试不存在。<a href="index.php">返回看板</a></div>');
}

/* All students who already submitted or were graded */
$students = db_all(
    "SELECT es.*, u.username, u.name, c.name AS class_name
       FROM exam_students es
       JOIN users u ON u.id = es.student_id
       LEFT JOIN classes c ON c.id = u.class_id
      WHERE es.exam_id = ? AND es.status IN ('submitted','graded')
      ORDER BY u.username ASC",
    array($examId)
);
if (!$students) {
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">该场考试还没有人交卷，无可打包。<a href="index.php?exam_id=' . $examId . '">返回看板</a></div>');
}

$questions = exam_questions($examId);

/* Per-question score map for the CSV */
$scoreMap = array();
foreach ($students as $s) {
    $sid = (int)$s['student_id'];
    foreach (db_all('SELECT question_id, score FROM answers WHERE exam_id = ? AND student_id = ?',
                array($examId, $sid)) as $a) {
        $scoreMap[$sid][(int)$a['question_id']] = $a['score'];
    }
    foreach (db_all('SELECT question_id, score FROM grading WHERE exam_id = ? AND student_id = ?',
                array($examId, $sid)) as $g) {
        $scoreMap[$sid][(int)$g['question_id']] = $g['score'];
    }
}

list($csvHeaders, $csvRows) = build_score_table($exam, $students, $questions, $scoreMap);
$csv    = csv_to_string($csvHeaders, $csvRows);
$attachmentCount = 0;
$readme = build_readme($exam, $students, count($questions), 0);

$zipPath = tempnam(sys_get_temp_dir(), 'paper_zip_');
if ($zipPath === false) {
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">无法创建临时文件，请检查服务器可写路径。</div>');
}

$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::OVERWRITE) !== true) {
    unlink($zipPath);
    exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">ZipArchive 初始化失败，请确认 PHP 已启用 ZipArchive 扩展。</div>');
}

foreach ($students as $s) {
    $sid     = (int)$s['student_id'];
    $answers = student_answers($examId, $sid);
    $shots   = array();
    foreach (student_uploads($examId, $sid) as $f) {
        $shots[(int)$f['question_id']][] = $f;
    }
    $graded = array();
    foreach (db_all('SELECT * FROM grading WHERE exam_id = ? AND student_id = ?', array($examId, $sid)) as $g) {
        $graded[(int)$g['question_id']] = $g;
    }

    /* The student row doubles as both the student info and exam_students row. */
    $studentFolder = zip_safe_name($s['username'] . '_' . $s['name']);
    $html = render_student_paper($exam, $s, $s, $questions, $answers, $shots, $graded, true);
    $zip->addFromString($studentFolder . '/答卷.html', $html);

    $seqByQuestion = array();
    foreach ($questions as $q) {
        $seqByQuestion[(int)$q['id']] = (int)$q['seq'];
    }
    $filesByQuestion = array();
    foreach (student_uploads($examId, $sid) as $f) {
        $qid = (int)$f['question_id'];
        $filesByQuestion[$qid][] = $f;
    }
    foreach ($filesByQuestion as $qid => $files) {
        $questionFolder = isset($seqByQuestion[$qid]) ? '第' . $seqByQuestion[$qid] . '题附件' : '题目附件';
        $n = 0;
        foreach ($files as $f) {
            $n++;
            $rel = (string)$f['file_path'];
            if ($rel === '' || strpos($rel, '..') !== false) {
                continue;
            }
            $abs = APP_ROOT . '/uploads/' . $rel;
            if (!is_file($abs)) {
                continue;
            }
            $origName = !empty($f['orig_name']) ? zip_safe_name($f['orig_name']) : basename($rel);
            $entryName = $studentFolder . '/附件/' . $questionFolder
                . '/附件' . str_pad((string)$n, 2, '0', STR_PAD_LEFT) . '_' . $origName;
            if ($zip->addFile($abs, $entryName)) {
                $attachmentCount++;
            }
        }
    }
}

$readme = build_readme($exam, $students, count($questions), $attachmentCount);

$zip->addFromString('成绩表.csv', $csv);
$zip->addFromString('README.txt', $readme);
$zip->close();

/* Stream the ZIP as a download, then clean up. */
$base = preg_replace('/[\\\\\/:*?"<>|]/u', '_', $exam['title']);
$dl   = $base . '_全班答卷_' . date('Ymd_His') . '.zip';

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $dl . '"');
header('Content-Length: ' . filesize($zipPath));
readfile($zipPath);
unlink($zipPath);

log_event('pack', '全班答卷打包下载，' . count($students) . ' 人', $examId, null);
exit;

/**
 * Build the score-table headers and rows.
 * @return array [headers, rows]
 */
function build_score_table($exam, $students, $questions, $scoreMap)
{
    $statusText = array(
        'assigned'  => '未开始',
        'ongoing'   => '答题中',
        'submitted' => '已交卷·待阅',
        'graded'    => '已阅卷',
    );
    $submitText = array('manual' => '手动', 'timeout' => '超时', 'force' => '强制');

    $headers = array('学号', '姓名', '班级', '状态', '开始时间', '交卷时间', '用时(分)', '交卷方式', '切屏次数');
    foreach ($questions as $q) {
        $headers[] = '第' . $q['seq'] . '题' . type_label($q['type'])
            . '/' . rtrim(rtrim(number_format($q['exam_score'], 1), '0'), '.') . '分';
    }
    $headers[] = '客观分';
    $headers[] = '主观分';
    $headers[] = '总分';

    $rows = array();
    foreach ($students as $s) {
        $sid  = (int)$s['student_id'];
        $used = '';
        if ($s['start_at'] && $s['submit_at']) {
            $used = round((strtotime($s['submit_at']) - strtotime($s['start_at'])) / 60);
        }
        $row = array(
            $s['username'],
            $s['name'],
            (string)$s['class_name'],
            isset($statusText[$s['status']]) ? $statusText[$s['status']] : $s['status'],
            (string)$s['start_at'],
            (string)$s['submit_at'],
            $used,
            isset($submitText[$s['submit_type']]) ? $submitText[$s['submit_type']] : '',
            (int)$s['blur_count'],
        );
        foreach ($questions as $q) {
            $qid = (int)$q['id'];
            $row[] = isset($scoreMap[$sid][$qid]) && $scoreMap[$sid][$qid] !== null
                ? rtrim(rtrim(number_format((float)$scoreMap[$sid][$qid], 1), '0'), '.')
                : '';
        }
        $row[] = rtrim(rtrim(number_format((float)$s['score_objective'], 1), '0'), '.');
        $row[] = $s['score_subjective'] === null
            ? '' : rtrim(rtrim(number_format((float)$s['score_subjective'], 1), '0'), '.');
        $row[] = $s['score_total'] === null
            ? '' : rtrim(rtrim(number_format((float)$s['score_total'], 1), '0'), '.');
        $rows[] = $row;
    }

    return array($headers, $rows);
}

/** Write a table to a memory stream and return the CSV string. */
function csv_to_string($headers, $rows)
{
    $fh = fopen('php://temp', 'w+');
    fwrite($fh, "\xEF\xBB\xBF"); /* UTF-8 BOM so Excel opens Chinese correctly */
    fputcsv($fh, $headers);
    foreach ($rows as $r) {
        fputcsv($fh, $r);
    }
    rewind($fh);
    $csv = stream_get_contents($fh);
    fclose($fh);
    return $csv;
}

/** Convert a name to a safe ZIP folder/file name. */
function zip_safe_name($name)
{
    $name = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]/u', '_', (string)$name);
    $name = trim($name);
    return $name === '' ? '未命名' : mb_substr($name, 0, 120);
}

/** Build the README text for the archive. */
function build_readme($exam, $students, $questionCount, $attachmentCount)
{
    $lines = array();
    $lines[] = '试卷打包说明';
    $lines[] = '================';
    $lines[] = '考试：' . $exam['title'];
    $lines[] = '考试 ID：' . (int)$exam['id'];
    $lines[] = '时长：' . (int)$exam['duration_min'] . ' 分钟';
    $lines[] = '打包时间：' . date('Y-m-d H:i:s');
    $lines[] = '学生人数：' . count($students);
    $lines[] = '题目数量：' . $questionCount;
    $lines[] = '';
    $lines[] = '文件说明：';
    $lines[] = '1. 每位学生一个独立目录：<学号>_<姓名>/答卷.html，包含完整答卷（前言+题目+学生作答+得分+参考答案）。';
    $lines[] = '2. 学生提交的原始附件放在对应目录的「附件/题目附件」下，共 ' . (int)$attachmentCount . ' 个。';
    $lines[] = '3. 截图也会内嵌 base64 到 HTML 中，样式已内联，可直接用浏览器打开/打印。';
    $lines[] = '4. 成绩表.csv 为全班成绩表，含各题得分与总分。';
    $lines[] = '5. 本打包仅包含已交卷或已阅卷的学生。';
    $lines[] = '';
    return implode("\r\n", $lines);
}
