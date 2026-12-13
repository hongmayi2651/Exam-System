<?php
/**
 * 考试控制：开考 / 统一收卷 / 强制交卷 / 延时
 */
require dirname(__DIR__) . '/lib/bootstrap.php';
$u = require_login(array('teacher', 'admin'));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('teacher/index.php');
}
csrf_check();

$examId = (int)post('exam_id');
$do     = post('do');
$exam   = get_exam($examId);
if (!$exam) {
    flash('考试不存在', 'err');
    redirect('teacher/index.php');
}

switch ($do) {
    case 'open':
        if ($exam['status'] !== 'ready') {
            flash('当前状态不能开考（需要先发布试卷）', 'err');
            break;
        }
        $qcnt = (int)db_val('SELECT COUNT(*) FROM exam_questions WHERE exam_id = ?', array($examId), 0);
        if ($qcnt === 0) {
            flash('试卷里还没有题目，不能开考', 'err');
            break;
        }
        $classIds = isset($_POST['class_ids']) && is_array($_POST['class_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $_POST['class_ids']), function ($id) {
                return $id > 0;
            })))
            : array();
        $validClasses = array();
        if ($classIds) {
            $in = implode(',', $classIds);
            $validClasses = db_all("SELECT id FROM classes WHERE id IN ($in)");
            if (count($validClasses) !== count($classIds)) {
                flash('所选班级无效，请刷新后重试', 'err');
                break;
            }
        }
        $existing = (int)db_val('SELECT COUNT(*) FROM exam_students WHERE exam_id=?', array($examId), 0);
        if (!$validClasses && $existing === 0) {
            flash('请至少选择一个考试班级，或先分配考生', 'err');
            break;
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $added = 0;
            if ($validClasses) {
                $in = implode(',', array_map(function ($c) { return (int)$c['id']; }, $validClasses));
                $students = db_all("SELECT id FROM users
                                     WHERE role='student' AND status=1 AND class_id IN ($in)");
                foreach ($students as $student) {
                    $added += db_exec(
                        'INSERT IGNORE INTO exam_students (exam_id,student_id,status) VALUES (?,?,?)',
                        array($examId, (int)$student['id'], 'assigned')
                    );
                }
            }
            $openAt  = now();
            $closeAt = date('Y-m-d H:i:s', strtotime($openAt) + (int)$exam['duration_min'] * 60);
            $updated = db_exec(
                "UPDATE exams SET status='running',open_at=?,close_at=?,updated_at=?
                  WHERE id=? AND status='ready'",
                array($openAt, $closeAt, now(), $examId)
            );
            if (!$updated) {
                throw new Exception('考试状态已变化，未能开考');
            }
            $pdo->commit();
            $classNames = array();
            foreach ($validClasses as $c) {
                $classNames[] = db_val('SELECT name FROM classes WHERE id=?', array((int)$c['id']), '');
            }
            log_event('open', '开考；班级：' . ($classNames ? implode('、', $classNames) : '沿用已分配名单')
                . '；新增考生 ' . $added . ' 人', $examId, null);
            flash('已开考，新增考生 ' . $added . ' 人；收卷时间 ' . fmt_dt($closeAt, 'H:i:s'), 'ok');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('开考失败：' . $e->getMessage(), 'err');
        }
        break;

    case 'restart':
        // 已结束考试重新开考：清空本场上一轮答卷、评分、附件和终端锁，重新计时。
        if ($exam['status'] !== 'finished') {
            flash('只有已结束的考试才能重新开考', 'err');
            break;
        }
        $qcnt = (int)db_val('SELECT COUNT(*) FROM exam_questions WHERE exam_id = ?', array($examId), 0);
        if ($qcnt === 0) {
            flash('试卷里还没有题目，不能重新开考', 'err');
            break;
        }
        $classIds = isset($_POST['class_ids']) && is_array($_POST['class_ids'])
            ? array_values(array_unique(array_filter(array_map('intval', $_POST['class_ids']), function ($id) {
                return $id > 0;
            })))
            : array();
        $validClasses = array();
        if ($classIds) {
            $in = implode(',', $classIds);
            $validClasses = db_all("SELECT id FROM classes WHERE id IN ($in)");
            if (count($validClasses) !== count($classIds)) {
                flash('所选班级无效，请刷新后重试', 'err');
                break;
            }
        }
        $existing = (int)db_val('SELECT COUNT(*) FROM exam_students WHERE exam_id=?', array($examId), 0);
        if (!$validClasses && $existing === 0) {
            flash('请至少选择一个考试班级，或先分配考生', 'err');
            break;
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $uploadRows = db_all('SELECT file_path FROM uploads WHERE exam_id=?', array($examId));
            db_exec('DELETE FROM grading WHERE exam_id=?', array($examId));
            db_exec('DELETE FROM anti_cheat_flags WHERE exam_id=?', array($examId));
            db_exec('DELETE FROM answers WHERE exam_id=?', array($examId));
            db_exec('DELETE FROM uploads WHERE exam_id=?', array($examId));
            db_exec('DELETE FROM exam_device_locks WHERE exam_id=?', array($examId));
            db_exec(
                "UPDATE exam_students SET
                    status='assigned',
                    start_at=NULL,
                    deadline_at=NULL,
                    submit_at=NULL,
                    submit_type=NULL,
                    ip=NULL,
                    session_token=NULL,
                    random_seed=NULL,
                    option_seed=NULL,
                    blur_count=0,
                    blur_seconds=0,
                    score_objective=0,
                    score_subjective=NULL,
                    score_total=NULL,
                    graded_by=NULL,
                    graded_at=NULL
                 WHERE exam_id=?",
                array($examId)
            );

            $added = 0;
            if ($validClasses) {
                $in = implode(',', array_map(function ($c) { return (int)$c['id']; }, $validClasses));
                $students = db_all("SELECT id FROM users
                                     WHERE role='student' AND status=1 AND class_id IN ($in)");
                foreach ($students as $student) {
                    $added += db_exec(
                        'INSERT IGNORE INTO exam_students (exam_id,student_id,status) VALUES (?,?,?)',
                        array($examId, (int)$student['id'], 'assigned')
                    );
                }
            }

            $openAt = now();
            $closeAt = date('Y-m-d H:i:s', strtotime($openAt) + (int)$exam['duration_min'] * 60);
            $updated = db_exec(
                "UPDATE exams SET status='running', open_at=?, close_at=?, updated_at=? 
                  WHERE id=? AND status='finished'",
                array($openAt, $closeAt, now(), $examId)
            );
            if (!$updated) {
                throw new Exception('考试状态已变化，未能重新开考');
            }
            $pdo->commit();

            foreach ($uploadRows as $upload) {
                $rel = isset($upload['file_path']) ? (string)$upload['file_path'] : '';
                if ($rel !== '' && strpos($rel, '..') === false) {
                    $abs = APP_ROOT . '/uploads/' . $rel;
                    if (is_file($abs)) {
                        @unlink($abs);
                    }
                }
            }
            $classNames = array();
            foreach ($validClasses as $c) {
                $classNames[] = db_val('SELECT name FROM classes WHERE id=?', array((int)$c['id']), '');
            }
            log_event('reopen', '重新开考并清空本场上一轮答卷、评分与附件；班级：'
                . ($classNames ? implode('、', $classNames) : '沿用已分配名单')
                . '；追加考生 ' . $added . ' 人', $examId, null);
            flash('已重新开考并清空上一轮答卷，收卷时间 ' . fmt_dt($closeAt, 'H:i:s'), 'ok');
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash('重新开考失败：' . $e->getMessage(), 'err');
        }
        break;

    case 'close':
        $rows = db_all("SELECT student_id FROM exam_students WHERE exam_id = ? AND status IN ('ongoing','assigned')",
            array($examId));
        $n = 0;
        foreach ($rows as $r) {
            finalize_exam($examId, (int)$r['student_id'], 'force');
            $n++;
        }
        db_exec("UPDATE exams SET status = 'finished', updated_at = ? WHERE id = ?", array(now(), $examId));
        log_event('close', '统一收卷，处理 ' . $n . ' 人', $examId, null);
        flash('已收卷，共处理 ' . $n . ' 名考生。', 'ok');
        break;

    case 'force_submit':
        $sid = (int)post('sid');
        if ($sid <= 0) {
            flash('参数错误', 'err');
            break;
        }
        finalize_exam($examId, $sid, 'force');
        log_event('force', '教师强制交卷', $examId, $sid);
        flash('已强制收该考生答卷。', 'ok');
        break;

    case 'reopen':
        // 进行中的考试临时延时
        $addMin = (int)post('add_min', 10);
        if ($addMin <= 0) { $addMin = 10; }
        $base    = $exam['close_at'] ? $exam['close_at'] : now();
        $newClose = date('Y-m-d H:i:s', strtotime($base) + $addMin * 60);
        db_exec("UPDATE exams SET status = 'running', close_at = ?, updated_at = ? WHERE id = ?",
            array($newClose, now(), $examId));
        // 同步延长个人截止时间
        db_exec("UPDATE exam_students SET deadline_at = DATE_ADD(deadline_at, INTERVAL ? MINUTE)
                  WHERE exam_id = ? AND status = 'ongoing' AND deadline_at IS NOT NULL",
            array($addMin, $examId));
        log_event('reopen', '延长 ' . $addMin . ' 分钟', $examId, null);
        flash('已延长 ' . $addMin . ' 分钟，新收卷时间 ' . fmt_dt($newClose, 'H:i:s'), 'ok');
        break;

    case 'change_device_code':
        $newCode = post('new_code');
        $confirmCode = post('confirm_code');
        if (!preg_match('/^[0-9]{6,12}$/', $newCode)) {
            flash('授权口令需为 6 至 12 位数字', 'err');
        } elseif (!hash_equals($newCode, $confirmCode)) {
            flash('两次输入的授权口令不一致', 'err');
        } else {
            set_setting('teacher_switch_code_hash', password_hash($newCode, PASSWORD_DEFAULT));
            log_event('device_code_change', '教师更新了终端切换授权口令', $examId, null);
            flash('终端切换授权口令已更新', 'ok');
        }
        break;

    default:
        flash('未知操作', 'err');
}

redirect('teacher/index.php?exam_id=' . $examId);
