-- 题库题目归档：从题库列表和新建试卷候选中隐藏，
-- 但保留 exam_questions、answers、uploads、grading 对历史题目的引用。
ALTER TABLE `questions`
  ADD COLUMN `archived_at` DATETIME DEFAULT NULL
  COMMENT '题库归档时间；空=正常，非空=从题库隐藏但保留历史试卷引用'
  AFTER `default_score`;

ALTER TABLE `questions`
  ADD KEY `idx_archived_at` (`archived_at`);
