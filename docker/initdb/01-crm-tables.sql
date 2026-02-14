-- This runs on first DB start.
-- Joomla installer will create its own tables. We add CRM tables after Joomla
-- is installed. These tables use the actual Joomla prefix (default: jos_).
-- If Joomla uses a different prefix, adjust here or use the install SQL via component.

-- NOTE: This file is a convenience for development.
-- The canonical schema is in components/com_crmstages/sql/install.mysql.utf8.sql
-- (with #__ prefix placeholders). This file uses "jos_" for direct Docker init.

CREATE TABLE IF NOT EXISTS `jos_crm_company` (
    `id`         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `name`       VARCHAR(255)    NOT NULL,
    `stage`      VARCHAR(30)     NOT NULL DEFAULT 'ice',
    `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    INDEX `idx_company_stage_updated` (`stage`, `updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jos_crm_event` (
    `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
    `company_id`    INT UNSIGNED    NOT NULL,
    `type`          VARCHAR(50)     NOT NULL,
    `payload_json`  JSON            NULL,
    `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `actor_user_id` INT UNSIGNED    NULL,
    `request_id`    VARCHAR(64)     NULL,
    PRIMARY KEY (`id`),
    INDEX `idx_event_company_created` (`company_id`, `created_at`),
    INDEX `idx_event_company_type_created` (`company_id`, `type`, `created_at`),
    INDEX `idx_event_request_id` (`request_id`),
    CONSTRAINT `fk_event_company` FOREIGN KEY (`company_id`)
        REFERENCES `jos_crm_company` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed data
INSERT INTO `jos_crm_company` (`id`, `name`, `stage`) VALUES
    (1, 'ООО «Альфа Тест»', 'ice'),
    (2, 'ООО «Бета Технологии»', 'ice'),
    (3, 'ООО «Гамма Решения»', 'ice');

