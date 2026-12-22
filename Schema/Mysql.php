<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Schema;

use PDO;

const VERSION = 3;

function version_1(PDO $pdo): void
{
    require_once __DIR__.'/Tables.php';
    createTables($pdo);
}

function version_2(PDO $pdo): void
{
    require_once __DIR__.'/Tables.php';
    addResend($pdo);
}

function version_3(PDO $pdo): void
{
    require_once __DIR__.'/Tables.php';
    addNotifyLimits($pdo);
}
