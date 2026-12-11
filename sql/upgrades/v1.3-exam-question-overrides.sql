-- 允许已发布试卷单独修改题目内容，不影响共享题库。
ALTER TABLE `exam_questions`
  ADD COLUMN `content_json` MEDIUMTEXT DEFAULT NULL
  COMMENT '本卷题目内容覆盖 JSON；空=沿用题库'
  AFTER `score`;
