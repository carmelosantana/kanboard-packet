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
