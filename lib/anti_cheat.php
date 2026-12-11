<?php
/**
 * 防作弊证据辅助：只生成人工复核线索，不直接判定作弊或扣分
 */
defined('APP_ROOT') or exit('Access denied');

/**
 * 文本规范化：移除空白、标点和常见代码换行差异
 */
function anti_cheat_normalize_text($text)
{
    $text = mb_strtolower((string)$text, 'UTF-8');
    $text = str_replace(array("\r\n", "\r"), "\n", $text);
    $text = preg_replace('/[\s\p{P}]+/u', '', $text);
    return trim((string)$text);
}

/** 简易字符 bigram 相似度，适合文本附件初筛 */
function anti_cheat_text_similarity($left, $right)
{
    $left = anti_cheat_normalize_text($left);
    $right = anti_cheat_normalize_text($right);
    if ($left === '' || $right === '') {
        return 0.0;
    }
    $chars = function ($text) {
        $len = mb_strlen($text, 'UTF-8');
        $set = array();
        if ($len < 2) {
            return array($text => true);
        }
        for ($i = 0; $i < $len - 1; $i++) {
            $set[mb_substr($text, $i, 2, 'UTF-8')] = true;
        }
        return $set;
    };
    $a = $chars($left);
    $b = $chars($right);
    $union = count(array_unique(array_merge(array_keys($a), array_keys($b))));
    if ($union === 0) {
        return 0.0;
    }
    $intersection = count(array_intersect(array_keys($a), array_keys($b)));
    return $intersection / $union;
}

function anti_cheat_flag_exists($examId, $studentId, $questionId, $type, $matchedStudentId)
{
    $evidence = db_val(
        'SELECT evidence FROM anti_cheat_flags
          WHERE exam_id = ? AND student_id = ? AND question_id = ? AND type = ?',
        array($examId, $studentId, $questionId, $type)
    );
    if ($evidence === null) {
        return false;
    }
    $data = jdec($evidence, array());
    return isset($data['matched_student_id']) && (int)$data['matched_student_id'] === (int)$matchedStudentId;
}

/**
 * 保存当前附件后记录精确重复与文本相似线索
 * @return array 是否发现证据及自动提示
 */
function anti_cheat_check_upload($examId, $studentId, $questionId, $uploadId, $relPath, $sha1)
{
    $warning = false;
    $matches = db_all(
        'SELECT id, student_id, question_id, orig_name, file_path, ext, sha1
           FROM uploads
          WHERE exam_id = ? AND id != ? AND sha1 = ?',
        array($examId, $uploadId, $sha1)
    );
    foreach ($matches as $m) {
        $otherId = (int)$m['student_id'];
        if ($otherId === (int)$studentId) {
            continue;
        }
        if (anti_cheat_flag_exists($examId, $studentId, $questionId, 'exact_sha1', $otherId)) {
            continue;
        }
        $evidence = array(
            'matched_student_id' => $otherId,
            'matched_upload_id' => (int)$m['id'],
            'matched_question_id' => (int)$m['question_id'],
            'sha1' => $sha1,
        );
        db_insert(
            'INSERT INTO anti_cheat_flags
             (exam_id,student_id,question_id,type,evidence,status,created_at)
             VALUES (?,?,?,?,?,\'pending\',?)',
            array($examId, $studentId, $questionId, 'exact_sha1',
                  json_encode($evidence, JSON_UNESCAPED_UNICODE), now())
        );
        $warning = true;
    }

    $textExt = array('txt', 'log', 'csv', 'sql', 'conf', 'cnf', 'ini', 'sh', 'py', 'php', 'java', 'cpp', 'c', 'h');
    $current = db_one('SELECT * FROM uploads WHERE id = ?', array($uploadId));
    if (!$current || !in_array(strtolower((string)$current['ext']), $textExt, true)) {
        return array($warning, false);
    }

    $absCurrent = APP_ROOT . '/uploads/' . $relPath;
    if (!is_file($absCurrent)) {
        return array($warning, false);
    }
    $left = @file_get_contents($absCurrent);
    if ($left === false) {
        return array($warning, false);
    }

    $candidates = db_all(
        'SELECT id, student_id, question_id, file_path, ext
           FROM uploads
          WHERE exam_id = ? AND question_id = ? AND id != ?',
        array($examId, $questionId, $uploadId)
    );
    $textMatch = false;
    foreach ($candidates as $m) {
        $otherId = (int)$m['student_id'];
        if ($otherId === (int)$studentId) {
            continue;
        }
        if (!in_array(strtolower((string)$m['ext']), $textExt, true)) {
            continue;
        }
        $absOther = APP_ROOT . '/uploads/' . $m['file_path'];
        if (!is_file($absOther)) {
            continue;
        }
        $right = @file_get_contents($absOther);
        if ($right === false) {
            continue;
        }
        $similarity = anti_cheat_text_similarity($left, $right);
        if ($similarity < 0.85) {
            continue;
        }
        if (anti_cheat_flag_exists($examId, $studentId, $questionId, 'text_similarity', $otherId)) {
            continue;
        }
        $evidence = array(
            'matched_student_id' => $otherId,
            'matched_upload_id' => (int)$m['id'],
            'matched_question_id' => (int)$m['question_id'],
            'similarity' => round($similarity, 4),
            'threshold' => 0.85,
        );
        db_insert(
            'INSERT INTO anti_cheat_flags
             (exam_id,student_id,question_id,type,evidence,status,created_at)
             VALUES (?,?,?,?,?,\'pending\',?)',
            array($examId, $studentId, $questionId, 'text_similarity',
                  json_encode($evidence, JSON_UNESCAPED_UNICODE), now())
        );
        $textMatch = true;
        $warning = true;
    }

    return array($warning, $textMatch);
}
