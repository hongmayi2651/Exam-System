<?php
/**
 * 学生答卷渲染（供“查看答卷”与“全班打包下载”共用）
 */
defined('APP_ROOT') or exit('Access denied');

/** 截图地址：内嵌时返回 base64 data URI */
function paper_image_src($f, $embed)
{
    if (!$embed) {
        return upload_url($f['file_path']);
    }
    $abs = APP_ROOT . '/uploads/' . $f['file_path'];
    if (is_file($abs)) {
        $mime = !empty($f['mime']) ? $f['mime'] : 'image/png';
        return 'data:' . $mime . ';base64,' . base64_encode(file_get_contents($abs));
    }
    return upload_url($f['file_path']);
}

/** 得分显示：'12 / 20' 或 '未评分' */
function paper_qscore($score, $full)
{
    if ($score === null) {
        return '未评分';
    }
    return rtrim(rtrim(number_format((float)$score, 1), '0'), '.')
        . ' / ' . rtrim(rtrim(number_format((float)$full, 1), '0'), '.');
}

/**
 * 渲染某学生完整答卷 HTML。
 * @param bool $embed 是否内嵌截图(base64)并内联样式（用于离线打包）
 */
function render_student_paper($exam, $stu, $es, $questions, $answers, $shots, $graded, $embed = false)
{
    $sectionTitle = array(
        'single'    => '一、单项选择题',
        'multi'     => '二、多项选择题',
        'judge'     => '三、判断题',
        'short'     => '四、简答题',
        'practical' => '五、实操题',
    );
    $statusText = array(
        'assigned'  => '未开始',
        'ongoing'   => '答题中',
        'submitted' => '已交卷待阅',
        'graded'    => '已阅卷',
    );
    $submitTypeText = array(
        'manual'  => '主动交卷',
        'timeout' => '超时',
        'force'   => '强制交卷',
    );
    $totalScore = 0;
    foreach ($questions as $q) {
        $totalScore += (float)$q['exam_score'];
    }
    $examId = (int)$exam['id'];
    $sid    = (int)$es['student_id'];
    $css    = '';
    if ($embed) {
        $css = @file_get_contents(APP_ROOT . '/assets/css/app.css');
    }

    ob_start();
    include __DIR__ . '/paper_template.php';
    return ob_get_clean();
}
