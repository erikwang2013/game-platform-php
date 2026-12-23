-- ============================================================
-- 兑换记录幂等键迁移
-- 2026-12-23
-- 客户端重试（提交成功但响应丢失）时按 (user_id, request_id) 命中同一笔兑换，
-- 避免二次兑换。install.sql 已包含等价定义，仅对新装有效。
-- 可重复执行：先查 information_schema 再决定是否 ALTER。
-- 用法: mysql -uUSER -p game_platform < install/migrations/2026_12_23_exchange_request_id.sql
-- ============================================================

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'game_exchange_record'
      AND COLUMN_NAME = 'request_id'
);

SET @ddl := IF(@col_exists = 0,
    'ALTER TABLE `game_exchange_record` ADD COLUMN `request_id` VARCHAR(64) DEFAULT NULL COMMENT ''客户端幂等键（同一用户唯一，重试返回原单）'' AFTER `spread_fee`',
    'SELECT ''game_exchange_record.request_id 已存在，跳过'' AS skipped'
);

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'game_exchange_record'
      AND INDEX_NAME = 'uk_user_request'
);

SET @ddl := IF(@idx_exists = 0,
    'ALTER TABLE `game_exchange_record` ADD UNIQUE KEY `uk_user_request` (`user_id`, `request_id`)',
    'SELECT ''game_exchange_record.uk_user_request 已存在，跳过'' AS skipped'
);

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
