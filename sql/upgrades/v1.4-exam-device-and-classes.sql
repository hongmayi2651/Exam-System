-- Exam terminal handoff protection.

CREATE TABLE IF NOT EXISTS `exam_device_locks` (
  `exam_id`         INT UNSIGNED NOT NULL,
  `device_hash`     CHAR(64) NOT NULL,
  `student_id`      INT UNSIGNED NOT NULL,
  `started_at`      DATETIME NOT NULL,
  `submitted_at`    DATETIME DEFAULT NULL,
  `last_seen_at`    DATETIME NOT NULL,
  `failed_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until`    DATETIME DEFAULT NULL,
  PRIMARY KEY (`exam_id`,`device_hash`),
  KEY `idx_exam_student` (`exam_id`,`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='考试终端考生锁';
