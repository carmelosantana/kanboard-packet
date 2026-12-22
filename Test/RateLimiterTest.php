<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Plugin\Packet\Model\FormStore;
use Kanboard\Plugin\Packet\Model\RateLimiter;
use KanboardTests\units\Base;
use PDO;

final class RateLimiterTest extends Base
{
    private PDO $pdo;
    private string $formId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = $this->container['db']->getConnection();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Packet\Schema\version_1($this->pdo);
        \Kanboard\Plugin\Packet\Schema\version_3($this->pdo);
        $project = (int) $this->container['projectModel']->create(['name' => 'Quota project']);
        $this->formId = (new FormStore($this->container))->create([
            'name' => 'Contact',
            'origin' => 'https://site.example',
            'fields' => 'message|Message|textarea|required',
            'project_id' => $project,
            'swimlane_id' => $this->container['swimlaneModel']->getFirstActiveSwimlaneId($project),
            'column_id' => $this->container['columnModel']->getFirstColumnId($project),
        ], false);
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        parent::tearDown();
    }

    public function testSourceCountersShareStorageAndRollForwardOnly(): void
    {
        $a = new RateLimiter($this->pdo);
        $b = new RateLimiter($this->pdo);
        for ($i = 0; $i < 10; ++$i) {
            $limiter = $i % 2 === 0 ? $a : $b;
            self::assertSame(0, $limiter->reserve($this->formId, '192.0.2.1', 1205));
        }
        self::assertSame(55, $b->reserve($this->formId, '::ffff:192.0.2.1', 1205));
        self::assertSame(0, $a->reserve($this->formId, '192.0.2.1', 1260));
        self::assertGreaterThan(0, $b->reserve($this->formId, '192.0.2.1', 1259));
        self::assertSame(1260, (int) $this->pdo->query('SELECT MIN(window_start) FROM packet_rate_limits')->fetchColumn());
    }

    public function testNotificationQuotaIsHourlyPerFormAndSeparateFromIntake(): void
    {
        $limiter = new RateLimiter($this->pdo);
        for ($i = 0; $i < RateLimiter::NOTIFY_LIMIT; ++$i) {
            self::assertTrue($limiter->reserveNotification($this->formId, 3600 + $i * 60));
        }
        self::assertFalse($limiter->reserveNotification($this->formId, 7199));
        self::assertSame(0, $limiter->reserve($this->formId, '192.0.2.1', 7199));
        self::assertTrue($limiter->reserveNotification($this->formId, 7200));
    }

    public function testNotificationsAreAlsoCappedAcrossAllForms(): void
    {
        $limiter = new RateLimiter($this->pdo);
        [$second, $third] = [$this->anotherForm(), $this->anotherForm()];
        self::assertSame(60, RateLimiter::NOTIFY_GLOBAL_LIMIT);
        for ($i = 0; $i < RateLimiter::NOTIFY_LIMIT; ++$i) {
            self::assertTrue($limiter->reserveNotification($this->formId, 3600 + $i));
            self::assertTrue($limiter->reserveNotification($second, 3600 + $i));
        }
        self::assertFalse($limiter->reserveNotification($third, 7199), 'the global bucket is full though this form has room');
        self::assertTrue($limiter->reserveNotification($third, 7200));
        $global = $this->pdo->query("SELECT hits FROM packet_notify_limits WHERE form_id = '*'")->fetchColumn();
        self::assertSame(1, (int) $global);
    }

    public function testLimitNoticesHaveASmallAllowanceAcrossAllForms(): void
    {
        $limiter = new RateLimiter($this->pdo);
        self::assertSame(5, RateLimiter::NOTICE_GLOBAL_LIMIT);
        $forms = [$this->formId];
        for ($i = 0; $i < RateLimiter::NOTICE_GLOBAL_LIMIT; ++$i) {
            $forms[] = $this->anotherForm();
        }
        $granted = [];
        foreach ($forms as $form) {
            self::assertSame(3600, $limiter->limitNotice($form, 3700), 'each form is refused for the first time');
            $granted[] = $limiter->reserveLimitNotice(3700);
        }
        self::assertSame([true, true, true, true, true, false], $granted);
        self::assertTrue($limiter->reserveLimitNotice(7200), 'the allowance resets next hour');
        $rows = $this->pdo->query("SELECT bucket, hits FROM packet_notify_limits WHERE form_id = '*'")->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame([-3 => 1], array_map('intval', $rows), 'notices use their own key, not the notification total');
    }

    public function testAggregateQuotaCoversDifferentSources(): void
    {
        $limiter = new RateLimiter($this->pdo);
        for ($i = 1; $i <= 60; ++$i) {
            self::assertSame(0, $limiter->reserve($this->formId, "192.0.2.$i", 1210));
        }
        self::assertSame(50, $limiter->reserve($this->formId, '198.51.100.1', 1210));
        self::assertSame(0, $limiter->reserve($this->formId, '198.51.100.1', 1260));
    }

    public function testIpv6NetworksAndUnknownPeerShareBoundedBuckets(): void
    {
        $limiter = new RateLimiter($this->pdo);
        for ($i = 1; $i <= 10; ++$i) {
            self::assertSame(0, $limiter->reserve($this->formId, "2001:db8:ab:cd::$i", 1200));
        }
        self::assertSame(60, $limiter->reserve($this->formId, '2001:db8:ab:cd::f', 1200));
        self::assertSame(0, $limiter->reserve($this->formId, '', 1260));
        self::assertSame(0, $limiter->reserve($this->formId, 'invalid-peer', 1260));
        $rows = $this->pdo->query('SELECT hits FROM packet_rate_limits WHERE bucket <> -1 AND window_start = 1260')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([2], array_map('intval', $rows));
    }

    public function testDatabaseTimeIsUsedByDefault(): void
    {
        $limiter = new RateLimiter($this->pdo);
        self::assertSame(0, $limiter->reserve($this->formId, '192.0.2.1'));
        $start = (int) $this->pdo->query('SELECT MIN(window_start) FROM packet_rate_limits')->fetchColumn();
        self::assertSame(0, $start % 60);
        self::assertEqualsWithDelta(time(), $start, 65);
    }

    public function testIndependentWorkersShareTheFirstReservationAndOverallQuota(): void
    {
        $temporary = DB_DRIVER === 'sqlite' ? tempnam(sys_get_temp_dir(), 'packet-quota-') : null;
        if ($temporary !== null) {
            $config = ['sqlite:'.$temporary, null, null];
            $fileDb = new PDO($config[0]);
            // Use the file-backed journal mode of the packaged Kanboard fixture.
            self::assertSame('wal', $fileDb->query('PRAGMA journal_mode=WAL')->fetchColumn());
            $fileDb->exec('CREATE TABLE projects (id INTEGER PRIMARY KEY)');
            \Kanboard\Plugin\Packet\Schema\version_1($fileDb);
            $insert = $fileDb->prepare('INSERT INTO packet_forms VALUES (?, 1, 1, 1, ?, ?, ?, 0)');
            $insert->execute([$this->formId, 'Contact', 'https://site.example', '{}']);
        } else {
            $dsn = DB_DRIVER === 'mysql' ? 'mysql:' : 'pgsql:';
            $config = [$dsn.'host='.DB_HOSTNAME.';dbname='.DB_NAME, DB_USERNAME, DB_PASSWORD];
        }

        try {
            self::assertSame(10, $this->runQuotaWorkers($config, true));
            self::assertSame(60, $this->runQuotaWorkers($config, false));
        } finally {
            if ($temporary !== null) {
                unset($insert, $fileDb);
                unlink($temporary);
            }
        }
    }

    private function anotherForm(): string
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Quota project '.uniqid()]);
        return (new FormStore($this->container))->create([
            'name' => 'Contact',
            'origin' => 'https://site.example',
            'fields' => 'message|Message|textarea|required',
            'project_id' => $project,
            'swimlane_id' => $this->container['swimlaneModel']->getFirstActiveSwimlaneId($project),
            'column_id' => $this->container['columnModel']->getFirstColumnId($project),
        ], false);
    }

    private function runQuotaWorkers(array $config, bool $singleSource): int
    {
        $workers = [];
        for ($index = 0; $index < 8; ++$index) {
            $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/quota-worker.php'], [
                ['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w'],
            ], $pipes);
            self::assertIsResource($process);
            $workers[] = [$process, $pipes, $index];
        }

        foreach ($workers as [, $pipes, $index]) {
            fwrite($pipes[0], json_encode([$config, $this->formId, $index, $singleSource], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
        }
        $accepted = 0;
        foreach ($workers as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $errors);
            self::assertMatchesRegularExpression('/\A[0-9]+\z/', $output);
            $accepted += (int) $output;
        }
        return $accepted;
    }
}
