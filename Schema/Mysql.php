<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Schema;

use PDO;

const VERSION = 1;

function version_1(PDO $pdo): void
{
    require_once __DIR__.'/Tables.php';
    createTables($pdo);
}
