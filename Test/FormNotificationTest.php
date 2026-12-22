<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Plugin\Packet\Model\FormNotification;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FormNotificationTest extends TestCase
{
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
        $notify->send($config, str_repeat('b', 32), 7);
        $notify->send($config, $form, 7);
        $notify->send($config, $form, 7);
        self::assertCount(2, $calls);
        self::assertSame($calls[0], $calls[1]);
        [$url, $key, $id, $message] = $calls[0];
        self::assertSame('https://mail.example.com/emails', $url);
        self::assertSame('site-key', $key);
        self::assertSame("packet-$form-7", $id);
        self::assertSame(['admin@example.com'], $message['to']);
        self::assertSame('forms@mail.example.com', $message['from']);
        self::assertStringContainsString('https://board.example.com/?controller=TaskViewController&action=show&task_id=7', $message['text']);
        $config[$form]['endpoint'] = 'http://mail.example.com/emails';
        $this->expectException(RuntimeException::class);
        $notify->send($config, $form, 7);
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
}
