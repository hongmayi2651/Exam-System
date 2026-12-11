-- Linux 考试系统防作弊一期增量脚本
-- 执行前请备份数据库；与 sql/install.sql 匹配

ALTER TABLE `exam_students`
  ADD COLUMN `random_seed` VARCHAR(64) DEFAULT NULL COMMENT '学生试卷题序随机种子',
  ADD COLUMN `option_seed` VARCHAR(64) DEFAULT NULL COMMENT '学生单选选项随机种子';

CREATE TABLE IF NOT EXISTS `anti_cheat_flags` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `exam_id`     INT UNSIGNED NOT NULL,
  `student_id`  INT UNSIGNED NOT NULL,
  `question_id` INT UNSIGNED DEFAULT NULL,
  `type`        VARCHAR(30) NOT NULL COMMENT 'exact_sha1/text_similarity',
  `evidence`    TEXT DEFAULT NULL COMMENT 'JSON 证据，不等同于作弊结论',
  `status`      ENUM('pending','reviewed','dismissed') NOT NULL DEFAULT 'pending',
  `reviewed_by` INT UNSIGNED DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `review_note` TEXT DEFAULT NULL,
  `created_at`  DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_exam_status` (`exam_id`,`status`,`created_at`),
  KEY `idx_student` (`exam_id`,`student_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='防作弊风险证据';
