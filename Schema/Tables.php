<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Schema;

use PDO;

function createTables(PDO $pdo): void
{
    $engine = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS packet_forms (
        public_id VARCHAR(32) NOT NULL PRIMARY KEY,
        project_id INTEGER NOT NULL,
        swimlane_id INTEGER NOT NULL,
        column_id INTEGER NOT NULL,
        name VARCHAR(100) NOT NULL,
        origin VARCHAR(270) NOT NULL,
        field_definitions TEXT NOT NULL,
        enabled SMALLINT NOT NULL DEFAULT 0,
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    )'.$engine);
    $pdo->exec('CREATE TABLE IF NOT EXISTS packet_rate_limits (
        form_id VARCHAR(32) NOT NULL,
        bucket INTEGER NOT NULL,
        window_start BIGINT NOT NULL,
        hits SMALLINT NOT NULL,
        PRIMARY KEY (form_id, bucket),
        FOREIGN KEY (form_id) REFERENCES packet_forms(public_id) ON DELETE CASCADE
    )'.$engine);
}

function addResend(PDO $pdo): void
{
    $pdo->exec('ALTER TABLE packet_forms ADD COLUMN resend_token_hash VARCHAR(64) NULL');
    $pdo->exec('CREATE UNIQUE INDEX packet_resend_tokens ON packet_forms (resend_token_hash)');
    $engine = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec('CREATE TABLE packet_resend_receipts (
        form_id VARCHAR(32) NOT NULL,
        key_hash VARCHAR(64) NOT NULL,
        body_hash VARCHAR(64) NOT NULL,
        message_id VARCHAR(36) NOT NULL,
        expires_at BIGINT NOT NULL,
        PRIMARY KEY (form_id, key_hash),
        FOREIGN KEY (form_id) REFERENCES packet_forms(public_id) ON DELETE CASCADE
    )'.$engine);
    $pdo->exec('CREATE INDEX packet_receipt_expiry ON packet_resend_receipts (form_id, expires_at)');
}

/** Notification quotas that span forms, such as the hourly total under form_id '*', so no foreign key. */
function addNotifyLimits(PDO $pdo): void
{
    $engine = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS packet_notify_limits (
        form_id VARCHAR(32) NOT NULL,
        bucket INTEGER NOT NULL,
        window_start BIGINT NOT NULL,
        hits SMALLINT NOT NULL,
        PRIMARY KEY (form_id, bucket)
    )'.$engine);
}
