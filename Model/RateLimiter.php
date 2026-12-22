<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use PDO;
use RuntimeException;

final class RateLimiter
{
    private const BUCKETS = 1024;
    private const FORM_BUCKET = -1;
    private const WINDOW_SECONDS = 60;
    private const SOURCE_LIMIT = 10;
    private const FORM_LIMIT = 60;
    private const NOTIFY_BUCKET = -2;
    private const NOTICE_BUCKET = -3;
    private const NOTIFY_WINDOW_SECONDS = 3600;
    public const NOTIFY_LIMIT = 30;
    public const NOTIFY_GLOBAL_LIMIT = 60;
    public const NOTICE_GLOBAL_LIMIT = 5;
    private const ALL_FORMS = '*';
    private const FORM_TABLE = 'packet_rate_limits';
    private const GLOBAL_TABLE = 'packet_notify_limits';

    public function __construct(private readonly PDO $pdo) {}

    public function reserve(string $formId, string $peer, ?int $now = null): int
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $now ??= $this->databaseTime($driver);
        $window = intdiv($now, self::WINDOW_SECONDS) * self::WINDOW_SECONDS;
        if ($this->increment($driver, $formId, $this->sourceBucket($formId, $peer), $window, self::SOURCE_LIMIT)
            && $this->increment($driver, $formId, self::FORM_BUCKET, $window, self::FORM_LIMIT)) {
            return 0;
        }
        return $window + self::WINDOW_SECONDS - $now;
    }

    public function reserveNotification(string $formId, ?int $now = null): bool
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $now ??= $this->databaseTime($driver);
        $window = intdiv($now, self::NOTIFY_WINDOW_SECONDS) * self::NOTIFY_WINDOW_SECONDS;
        // Both buckets need room. A slot taken from the form's bucket when the total is full stays
        // spent: the caps count attempts, not delivered mail.
        return $this->increment($driver, $formId, self::NOTIFY_BUCKET, $window, self::NOTIFY_LIMIT)
            && $this->increment($driver, self::ALL_FORMS, self::NOTIFY_BUCKET, $window, self::NOTIFY_GLOBAL_LIMIT, self::GLOBAL_TABLE);
    }

    /** The window start the first time a form is refused a notification in it, else null. Uses no notification slot. */
    public function limitNotice(string $formId, ?int $now = null): ?int
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $now ??= $this->databaseTime($driver);
        $window = intdiv($now, self::NOTIFY_WINDOW_SECONDS) * self::NOTIFY_WINDOW_SECONDS;
        return $this->increment($driver, $formId, self::NOTICE_BUCKET, $window, 1) ? $window : null;
    }

    /** Takes one of the few limit notices all forms share in $window's hour; false when they are used up. */
    public function reserveLimitNotice(int $window): bool
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $window = intdiv($window, self::NOTIFY_WINDOW_SECONDS) * self::NOTIFY_WINDOW_SECONDS;
        return $this->increment($driver, self::ALL_FORMS, self::NOTICE_BUCKET, $window, self::NOTICE_GLOBAL_LIMIT, self::GLOBAL_TABLE);
    }

    private function increment(string $driver, string $formId, int $bucket, int $window, int $limit, string $table = self::FORM_TABLE): bool
    {
        $conflict = match ($driver) {
            'mysql' => "ON DUPLICATE KEY UPDATE bucket = $table.bucket",
            'pgsql', 'sqlite' => 'ON CONFLICT (form_id, bucket) DO NOTHING',
            default => throw new RuntimeException('Unsupported quota database.'),
        };
        $insert = $this->pdo->prepare(
            "INSERT INTO $table (form_id, bucket, window_start, hits) VALUES (?, ?, ?, 0) ".$conflict,
        );
        $insert->execute([$formId, $bucket, $window]);

        $update = $this->pdo->prepare(
            "UPDATE $table
             SET hits = CASE WHEN window_start < ? THEN 1 ELSE hits + 1 END, window_start = ?
             WHERE form_id = ? AND bucket = ?
             AND (window_start < ? OR (window_start = ? AND hits < ?))",
        );
        $update->execute([$window, $window, $formId, $bucket, $window, $window, $limit]);
        return $update->rowCount() === 1;
    }

    private function databaseTime(string $driver): int
    {
        $sql = match ($driver) {
            'mysql' => 'SELECT UNIX_TIMESTAMP()',
            'pgsql' => 'SELECT FLOOR(EXTRACT(EPOCH FROM clock_timestamp()))',
            'sqlite' => "SELECT strftime('%s', 'now')",
            default => throw new RuntimeException('Unsupported quota database.'),
        };
        $now = (int) $this->pdo->query($sql)->fetchColumn();
        if ($now < 1) {
            throw new RuntimeException('Quota database time unavailable.');
        }
        return $now;
    }

    private function sourceBucket(string $formId, string $peer): int
    {
        $packed = filter_var($peer, FILTER_VALIDATE_IP) === false ? '' : inet_pton($peer);
        if (strlen($packed) === 16) {
            $packed = str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")
                ? substr($packed, -4)
                : substr($packed, 0, 8);
        }
        $digest = hash('sha256', $formId.$packed, true);
        return unpack('n', $digest)[1] % self::BUCKETS;
    }
}
