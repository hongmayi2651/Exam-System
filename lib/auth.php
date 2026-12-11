<?php
/**
 * 登录 / 权限
 */
defined('APP_ROOT') or exit('Access denied');

/** 当前登录用户（数组或 null） */
function current_user()
{
    static $user = null;
    static $loaded = false;
    if ($loaded) {
        return $user;
    }
    $loaded = true;
    if (empty($_SESSION['uid'])) {
        return null;
    }
    $u = db_one('SELECT * FROM users WHERE id = ? AND status = 1', array($_SESSION['uid']));
    if (!$u) {
        return null;
    }
    // 单点登录校验
    global $CONFIG;
    if (!empty($CONFIG['site']['single_session'])) {
        $sessToken = isset($_SESSION['token']) ? $_SESSION['token'] : '';
        if ($u['active_session'] !== null && $u['active_session'] !== ''
            && !hash_equals((string)$u['active_session'], (string)$sessToken)) {
            do_logout(false);
            return null;
        }
    }
    $user = $u;
    return $user;
}

/** 要求登录，可限定角色 */
function require_login($roles = null)
{
    $u = current_user();
    if (!$u) {
        if (is_ajax()) {
            json_out(array('ok' => false, 'msg' => '登录已失效，请重新登录'), 401);
        }
        $_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
        redirect('index.php?err=expired');
    }
    if ($roles !== null) {
        $roles = (array)$roles;
        if (!in_array($u['role'], $roles, true)) {
            http_response_code(403);
            exit('<div style="font:14px/1.8 Microsoft YaHei;padding:40px">无权限访问该页面。'
                . '<br><a href="' . h(base_url('index.php')) . '">返回首页</a></div>');
        }
    }
    return $u;
}

function is_ajax()
{
    return (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false);
}

/** Ensure a persistent browser-terminal token exists; it is deliberately not cleared on logout. */
function ensure_exam_device_cookie()
{
    $name = 'LNXEXAMDEVICE';
    if (isset($_COOKIE[$name]) && preg_match('/^[a-f0-9]{64}$/', $_COOKIE[$name])) {
        return true;
    }

    $token = bin2hex(random_bytes(32));
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie($name, $token, time() + 31536000, '/', '', $secure, true);
    $_COOKIE[$name] = $token;
    return false;
}

function exam_device_hash()
{
    $token = isset($_COOKIE['LNXEXAMDEVICE']) ? (string)$_COOKIE['LNXEXAMDEVICE'] : '';
    return preg_match('/^[a-f0-9]{64}$/', $token) ? hash('sha256', $token) : '';
}

/**
 * Claim this browser terminal for a student in a running exam.
 * Returns false if another student's lock already owns this terminal.
 */
function claim_exam_device($examId, $studentId)
{
    $deviceHash = exam_device_hash();
    if ($deviceHash === '') {
        return false;
    }

    db_exec(
        'INSERT IGNORE INTO exam_device_locks
            (exam_id,device_hash,student_id,started_at,last_seen_at)
         VALUES (?,?,?,?,?)',
        array($examId, $deviceHash, $studentId, now(), now())
    );
    $lock = db_one('SELECT student_id FROM exam_device_locks WHERE exam_id=? AND device_hash=?',
        array($examId, $deviceHash));
    if (!$lock || (int)$lock['student_id'] !== (int)$studentId) {
        return false;
    }
    db_exec('UPDATE exam_device_locks SET last_seen_at=? WHERE exam_id=? AND device_hash=?',
        array(now(), $examId, $deviceHash));
    return true;
}

/**
 * Check whether this browser terminal is already associated with another
 * student in an exam the new student is assigned to.
 */
function authorize_exam_device_login($studentId, $deviceHash, $teacherCode)
{
    if ($deviceHash === '') {
        return array(false, '浏览器设备识别不可用，请启用 Cookie 后重试', false);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $conflicts = db_all(
            "SELECT l.exam_id,l.device_hash,l.student_id,l.failed_attempts,l.locked_until
               FROM exam_device_locks l
               JOIN exams e ON e.id=l.exam_id AND e.status='running'
               JOIN exam_students target_es
                 ON target_es.exam_id=l.exam_id AND target_es.student_id=?
                AND target_es.status IN ('assigned','ongoing')
              WHERE l.device_hash=? AND l.student_id<>?
              FOR UPDATE",
            array($studentId, $deviceHash, $studentId)
        );
        if (!$conflicts) {
            $pdo->commit();
            return array(true, '', false);
        }

        foreach ($conflicts as $conflict) {
            if ($conflict['locked_until'] && strtotime($conflict['locked_until']) > time()) {
                $pdo->commit();
                return array(false, '教师授权口令尝试次数过多，请稍后再试或联系教师', true);
            }
        }

        $codeHash = setting('teacher_switch_code_hash', '');
        if ($codeHash === '') {
            $pdo->rollBack();
            return array(false, '尚未设置教师授权口令，请先由教师登录考试看板设置', false);
        }
        if ($teacherCode === '') {
            $pdo->commit();
            return array(false, '该终端已关联其他考生，请输入教师授权口令后继续', true);
        }
        if (!password_verify($teacherCode, $codeHash)) {
            foreach ($conflicts as $conflict) {
                $attempts = (int)$conflict['failed_attempts'] + 1;
                db_exec(
                    'UPDATE exam_device_locks
                        SET failed_attempts=?, locked_until=IF(? >= 5, DATE_ADD(?, INTERVAL 15 MINUTE), NULL)
                      WHERE exam_id=? AND device_hash=?',
                    array($attempts, $attempts, now(), $conflict['exam_id'], $deviceHash)
                );
            }
            $pdo->commit();
            return array(false, '教师授权口令错误', true);
        }

        foreach ($conflicts as $conflict) {
            db_exec(
                'UPDATE exam_device_locks
                    SET student_id=?, started_at=?, submitted_at=NULL, last_seen_at=?,
                        failed_attempts=0, locked_until=NULL
                  WHERE exam_id=? AND device_hash=?',
                array($studentId, now(), now(), $conflict['exam_id'], $deviceHash)
            );
        }
        $pdo->commit();
        return array(true, '', false);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * 登录校验
 * @return array [ok(bool), msg(string), user(array|null)]
 */
function do_login($username, $password, $deviceHash = '', $teacherCode = '')
{
    $u = db_one('SELECT * FROM users WHERE username = ?', array($username));
    if (!$u) {
        return array(false, '账号或密码错误', null);
    }
    if ((int)$u['status'] !== 1) {
        return array(false, '该账号已停用，请联系管理员', null);
    }
    if (!password_verify($password, $u['password'])) {
        return array(false, '账号或密码错误', null);
    }

    if ($u['role'] === 'student') {
        list($deviceAllowed, $deviceMessage, $needsTeacherCode) =
            authorize_exam_device_login((int)$u['id'], $deviceHash, $teacherCode);
        if (!$deviceAllowed) {
            return array(false, $deviceMessage, null, $needsTeacherCode);
        }
    }

    $token = bin2hex(random_bytes(16));
    db_exec('UPDATE users SET active_session = ?, last_login_at = ?, last_login_ip = ? WHERE id = ?',
        array($token, now(), isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null, $u['id']));

    session_regenerate_id(true);
    $_SESSION['uid']   = (int)$u['id'];
    $_SESSION['token'] = $token;
    $_SESSION['role']  = $u['role'];

    log_event('login', '用户 ' . $u['username'] . ' 登录');
    return array(true, '登录成功', $u);
}

/** 退出登录 */
function do_logout($clearSession = true)
{
    if (!empty($_SESSION['uid'])) {
        db_exec('UPDATE users SET active_session = NULL WHERE id = ?', array($_SESSION['uid']));
    }
    if ($clearSession) {
        $_SESSION = array();
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    } else {
        unset($_SESSION['uid'], $_SESSION['token'], $_SESSION['role']);
    }
}
