<?php

declare(strict_types=1);

use Kanboard\Plugin\Packet\Model\RateLimiter;

require __DIR__.'/../../Model/RateLimiter.php';

[[$dsn, $user, $password], $formId, $index, $singleSource] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$pdo = new PDO($dsn, $user, $password);
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA synchronous = NORMAL');
}

$limiter = new RateLimiter($pdo);
$accepted = 0;
for ($request = 0; $request < 15; ++$request) {
    $peer = $singleSource ? '192.0.2.1' : '198.51.100.'.($index * 15 + $request + 1);
    if ($limiter->reserve($formId, $peer, $singleSource ? 1200 : 1260) === 0) {
        ++$accepted;
    }
}
echo $accepted;
