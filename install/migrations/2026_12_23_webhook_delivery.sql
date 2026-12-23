-- ============================================================
-- Webhook 按订阅者重试队列表迁移
-- 2026-12-23
-- 投递失败按订阅者落行，由 WebhookRetryWorker 退避重投，避免一个坏订阅者拖累整个事件重放。
-- install.sql 已包含等价定义，仅对新装有效。
-- 用法: mysql -uUSER -p game_platform < install/migrations/2026_12_23_webhook_delivery.sql
-- ============================================================

CREATE TABLE IF NOT EXISTS `game_webhook_delivery` (
    `id` BIGINT UNSIGNED NOT NULL COMMENT '主键ID，由snowflake生成',
    `subscription_key` VARCHAR(100) NOT NULL COMMENT '订阅键（PlatformConfig key：{userId}_{hookId}）',
    `user_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '订阅所属用户ID',
    `url` VARCHAR(500) NOT NULL COMMENT '回调地址',
    `event` VARCHAR(100) NOT NULL COMMENT '事件类型',
    `event_id` VARCHAR(100) NOT NULL COMMENT '事件幂等键（与 subscription_key 联合唯一）',
    `body` MEDIUMTEXT NOT NULL COMMENT '完整投递请求体 JSON',
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '已尝试次数：首次直投失败记为 1，重试每次 +1',
    `next_attempt_at` DATETIME NOT NULL COMMENT '下次可尝试时间（兼作多实例认领租约）',
    `status` TINYINT NOT NULL DEFAULT 0 COMMENT '状态: 0=pending 1=dead',
    `last_error` VARCHAR(500) NOT NULL DEFAULT '' COMMENT '最近一次失败原因',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_sub_event` (`subscription_key`, `event_id`),
    KEY `idx_status_next` (`status`, `next_attempt_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Webhook 按订阅者重试队列';
