<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Plugin\Packet\Job\FormNotificationJob;
use Kanboard\Plugin\Packet\Model\FormNotification;
use Kanboard\Plugin\Packet\Model\NotificationFailed;
use KanboardTests\units\Base;
use Psr\Log\AbstractLogger;
use RuntimeException;

final class FormNotificationTest extends Base
{
    private ?string $pem = null;

    protected function tearDown(): void
    {
        foreach ([$this->pem, $this->pem.'.request'] as $file) {
            if ($file !== null && is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function testOnlyConfiguredFormsSendAndRetriesUseSameKey(): void
    {
        $calls = [];
        $notify = new FormNotification(static function (...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $form = str_repeat('a', 32);
        $config = [$form => [
            'endpoint' => 'https://mail.example.com/emails',
            'key' => 'site-key',
            'board' => 'https://board.example.com',
            'from' => 'forms@mail.example.com',
            'to' => 'admin@example.com',
        ]];
        $event = '0123456789abcdef0123456789abcdef';
        $notify->send($config, str_repeat('b', 32), 7, $event);
        $notify->send($config, $form, 7, $event);
        $notify->send($config, $form, 7, $event);
        self::assertCount(2, $calls);
        self::assertSame($calls[0], $calls[1]);
        [$url, $key, $id, $message] = $calls[0];
        self::assertSame('https://mail.example.com/emails', $url);
        self::assertSame('site-key', $key);
        self::assertSame("packet-$form-7-$event", $id);
        self::assertSame(['admin@example.com'], $message['to']);
        self::assertSame('forms@mail.example.com', $message['from']);
        self::assertStringContainsString('https://board.example.com/?controller=TaskViewController&action=show&task_id=7', $message['text']);
        $notify->send($config, $form, 7, str_repeat('e', 32));
        self::assertSame("packet-$form-7-".str_repeat('e', 32), $calls[2][2], 'a reused task id with a new event gets a new key');
        $config[$form]['endpoint'] = 'http://mail.example.com/emails';
        $this->expectException(RuntimeException::class);
        $notify->send($config, $form, 7, $event);
    }

    public function testFromMustBeAnAddressOrANamedAddress(): void
    {
        $form = str_repeat('a', 32);
        $sent = [];
        $notify = new FormNotification(static function (string $url, string $key, string $id, array $message) use (&$sent): void {
            $sent[] = $message['from'];
        });
        $site = ['endpoint' => 'https://mail.example.com/emails', 'key' => 'k', 'board' => 'https://board.example.com',
            'to' => 'admin@example.com'];
        $good = ['forms@mail.example.com', 'Website forms <forms@mail.example.com>', '"Forms, Inc." <forms@mail.example.com>'];
        foreach ($good as $from) {
            $notify->send([$form => $site + ['from' => $from]], $form, 7, str_repeat('e', 32));
        }
        self::assertSame($good, $sent);
        $bad = ['not an address', 'a@example.com, b@example.com', 'Forms <not-an-address>', '<forms@mail.example.com> extra',
            'Forms, Inc. <forms@mail.example.com>', 'Forms <a@example.com> <b@example.com>', '"Forms" Inc" <forms@mail.example.com>'];
        foreach ($bad as $from) {
            try {
                $notify->send([$form => $site + ['from' => $from]], $form, 7, str_repeat('e', 32));
                self::fail("accepted from: $from");
            } catch (RuntimeException $error) {
                self::assertSame('Invalid notification sender.', $error->getMessage());
            }
        }
        self::assertCount(3, $sent);
    }

    public function testLimitNoticeGoesToTheFormsRecipientOncePerWindowKey(): void
    {
        $form = str_repeat('a', 32);
        $calls = [];
        $notify = new FormNotification(static function (...$args) use (&$calls): void {
            $calls[] = $args;
        });
        $config = [$form => [
            'endpoint' => 'https://mail.example.com/emails', 'key' => 'site-key', 'board' => 'https://board.example.com',
            'from' => 'forms@mail.example.com', 'to' => 'admin@example.com',
        ]];
        $notify->sendLimitNotice($config, str_repeat('b', 32), 3600);
        $notify->sendLimitNotice($config, $form, 3600);
        self::assertCount(1, $calls);
        [$url, $key, $id, $message] = $calls[0];
        self::assertSame(['https://mail.example.com/emails', 'site-key', "packet-$form-limit-3600"], [$url, $key, $id]);
        self::assertSame(['admin@example.com'], $message['to']);
        self::assertSame('Form notification limit reached for this hour', $message['subject']);
        self::assertStringContainsString('still create tasks', $message['text']);
        self::assertStringContainsString('https://board.example.com', $message['text']);
    }

    public function testLimitNoticeJobLogsFailuresByForm(): void
    {
        $lines = [];
        unset($this->container['logger']);
        $this->container['logger'] = new class($lines) extends AbstractLogger {
            public function __construct(private array &$lines) {}
            public function log($level, $message, array $context = []): void { $this->lines[] = (string) $message; }
        };
        $this->container['packetLimitNotice'] = $this->container->protect(static function (): void {
            throw new NotificationFailed(NotificationFailed::TIMEOUT);
        });
        (new \Kanboard\Plugin\Packet\Job\FormLimitNoticeJob($this->container))->execute(str_repeat('a', 32), 3600);
        self::assertSame(['Packet limit notice failed for form '.str_repeat('a', 32).': '.NotificationFailed::TIMEOUT], $lines);
    }

    public function testMalformedEventIdIsRefused(): void
    {
        $form = str_repeat('a', 32);
        $notify = new FormNotification(static function (): void {
            self::fail('no send without a valid event id');
        });
        $config = [$form => [
            'endpoint' => 'https://mail.example.com/emails', 'key' => 'k', 'board' => 'https://board.example.com',
            'from' => 'forms@mail.example.com', 'to' => 'admin@example.com',
        ]];
        foreach (['', '1700000000', str_repeat('E', 32), str_repeat('e', 31), str_repeat('e', 32)."\n"] as $event) {
            try {
                $notify->send($config, $form, 7, $event);
                self::fail('accepted event id: '.json_encode($event));
            } catch (RuntimeException $error) {
                self::assertSame('Invalid notification destination.', $error->getMessage());
            }
        }
    }

    public function testEachQueuedJobGetsItsOwnEventIdAndReplaysKeepIt(): void
    {
        $form = str_repeat('a', 32);
        $first = (new FormNotificationJob($this->container))->withParams($form, 7)->getJobParams();
        $second = (new FormNotificationJob($this->container))->withParams($form, 7)->getJobParams();
        self::assertSame([$form, 7], array_slice($first, 0, 2));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $first[2]);
        self::assertNotSame($first[2], $second[2], 'the same form and task queued twice gets two keys');

        $seen = [];
        $this->container['packetNotify'] = $this->container->protect(static function (string $formId, int $taskId, string $event) use (&$seen): void {
            $seen[] = $event;
        });
        $replayed = unserialize(serialize($first));
        (new FormNotificationJob($this->container))->execute(...$replayed);
        (new FormNotificationJob($this->container))->execute(...$replayed);
        self::assertSame([$first[2], $first[2]], $seen, 'a replay sends the same event id');
    }

    public function testResponseBodyIsCappedSoAHostileEndpointCannotExhaustMemory(): void
    {
        $buffer = '';
        $write = FormNotification::collector($buffer, 8);
        self::assertSame(5, $write(null, 'abcde'));
        self::assertSame(0, $write(null, 'fghij'));
        self::assertSame('abcde', $buffer);
        self::assertSame(0, $write(null, 'x'), 'stays aborted after the cap is crossed');
        self::assertLessThanOrEqual(65536, FormNotification::RESPONSE_BYTES);
    }

    public function testRealCurlStopsReadingAReplyThatCrossesTheLimitOverSeveralChunks(): void
    {
        $failure = $this->postToStub('big');
        self::assertSame(NotificationFailed::OVERSIZED, $failure->reason);
    }

    public function testRealCurlDeliversAndReportsHttpStatusWithoutTheBody(): void
    {
        self::assertNull($this->postToStub('ok'));
        $request = (string) file_get_contents($this->pem.'.request');
        self::assertStringContainsString('Idempotency-Key: packet-test', $request);
        self::assertStringContainsString('Authorization: Bearer stub-key', $request);
        $failure = $this->postToStub('status');
        self::assertSame('HTTP 503', $failure->reason);
        self::assertStringNotContainsString('secret-body-text', $failure->getMessage());
        self::assertStringNotContainsString('stub-key', $failure->getMessage());
    }

    public function testRealCurlGivesUpOnASlowReplyAfterFiveSeconds(): void
    {
        self::assertSame(5, FormNotification::TIMEOUT_SECONDS);
        $started = microtime(true);
        $failure = $this->postToStub('slow');
        self::assertSame(NotificationFailed::TIMEOUT, $failure->reason);
        self::assertLessThan(7.5, microtime(true) - $started);
    }

    public function testJobLogsTheFailureReasonButNeverTheKey(): void
    {
        $lines = [];
        unset($this->container['logger']);
        $this->container['logger'] = new class($lines) extends AbstractLogger {
            public function __construct(private array &$lines) {}
            public function log($level, $message, array $context = []): void { $this->lines[] = (string) $message; }
        };
        $this->container['packetNotify'] = $this->container->protect(static function (): void {
            throw new NotificationFailed(NotificationFailed::OVERSIZED);
        });
        (new FormNotificationJob($this->container))->execute(str_repeat('a', 32), 9, str_repeat('e', 32));
        self::assertSame(['Packet notification failed for task 9: '.NotificationFailed::OVERSIZED], $lines);
    }

    private function postToStub(string $mode): ?NotificationFailed
    {
        $this->pem ??= $this->certificate();
        $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/mail-stub.php', $this->pem, $mode], [
            ['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);
        $port = (int) trim((string) fgets($pipes[1]));
        self::assertGreaterThan(0, $port, 'the stub did not start');
        $failure = null;
        try {
            FormNotification::post("https://localhost:$port/emails", 'stub-key', 'packet-test', ['to' => ['a@example.org']], [
                CURLOPT_CAINFO => $this->pem,
                CURLOPT_RESOLVE => ["localhost:$port:127.0.0.1"],
            ]);
        } catch (NotificationFailed $caught) {
            $failure = $caught;
        } finally {
            proc_terminate($process);
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
        return $failure;
    }

    private function certificate(): string
    {
        $dir = sys_get_temp_dir();
        $cnf = tempnam($dir, 'packet-cnf-');
        file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nsubjectAltName=DNS:localhost\nbasicConstraints=critical,CA:TRUE\n");
        $options = ['config' => $cnf, 'x509_extensions' => 'ext', 'req_extensions' => 'ext', 'digest_alg' => 'sha256'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + $options);
        $csr = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        $cert = openssl_csr_sign($csr, null, $key, 1, $options);
        openssl_x509_export($cert, $pemCert);
        openssl_pkey_export($key, $pemKey, null, $options);
        unlink($cnf);
        $pem = tempnam($dir, 'packet-stub-');
        file_put_contents($pem, $pemCert.$pemKey);
        return $pem;
    }
}
