<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Plugin\Packet\Plugin;
use KanboardTests\units\Base;
use Psr\Log\AbstractLogger;

final class MailConfigTest extends Base
{
    private array $lines = [];
    private ?string $file = null;

    protected function setUp(): void
    {
        parent::setUp();
        unset($this->container['logger']);
        $this->container['logger'] = new class($this->lines) extends AbstractLogger {
            public function __construct(private array &$lines) {}
            public function log($level, $message, array $context = []): void { $this->lines[] = [$level, (string) $message]; }
        };
    }

    protected function tearDown(): void
    {
        putenv('PACKET_MAIL_CONFIG');
        if ($this->file !== null && is_file($this->file)) {
            chmod($this->file, 0600);
            unlink($this->file);
        }
        parent::tearDown();
    }

    public function testMissingFileDisablesNotificationsWithOneLogLineAndNoWarning(): void
    {
        $config = $this->boot('/nonexistent/packet-mail.json');
        error_clear_last();
        self::assertSame([], $config());
        self::assertSame([], $config());
        self::assertNull(error_get_last());
        self::assertSame([['error', 'Packet notifications are off: PACKET_MAIL_CONFIG is missing or unreadable.']], $this->lines);
    }

    public function testInvalidJsonDisablesNotificationsWithOneLogLine(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'packet-mail-');
        file_put_contents($this->file, '{"key": "secret-value"');
        $config = $this->boot($this->file);
        self::assertSame([], $config());
        self::assertSame([], $config());
        self::assertSame([['error', 'Packet notifications are off: PACKET_MAIL_CONFIG is not a JSON object of forms.']], $this->lines);
    }

    public function testReadableFileIsReadOncePerProcess(): void
    {
        $this->file = tempnam(sys_get_temp_dir(), 'packet-mail-');
        $site = ['to' => 'owner@example.org'];
        file_put_contents($this->file, json_encode([str_repeat('a', 32) => $site]));
        $config = $this->boot($this->file);
        self::assertSame([str_repeat('a', 32) => $site], $config());
        unlink($this->file);
        self::assertSame([str_repeat('a', 32) => $site], $config());
        self::assertSame([], $this->lines);
    }

    public function testWithoutTheVariableNothingIsRegistered(): void
    {
        putenv('PACKET_MAIL_CONFIG');
        (new Plugin($this->container))->initialize();
        self::assertFalse(isset($this->container['packetMailConfig']));
        self::assertFalse(isset($this->container['packetNotify']));
        self::assertFalse(isset($this->container['packetLimitNotice']));
    }

    private function boot(string $path): \Closure
    {
        putenv('PACKET_MAIL_CONFIG='.$path);
        (new Plugin($this->container))->initialize();
        self::assertTrue(isset($this->container['packetNotify'], $this->container['packetLimitNotice']));
        return fn (): array => $this->container['packetMailConfig'];
    }
}
