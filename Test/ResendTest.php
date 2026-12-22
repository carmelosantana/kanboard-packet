<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Plugin\Packet\Model\FormStore;
use Kanboard\Plugin\Packet\Model\ResendService;
use Kanboard\Plugin\Packet\Model\SubmissionService;
use KanboardTests\units\Base;

final class ResendTest extends Base
{
    private FormStore $forms;
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\Packet\Schema\version_1($pdo);
        $this->forms = new FormStore($this->container);
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Mail']);
    }

    public function testUpgradeAndDedicatedResendCredentials(): void
    {
        $input = ['project_id' => $this->project, 'name' => 'Leads'];
        $website = $this->forms->create($input + ['origin' => 'https://example.org', 'fields' => 'name|Name|text|required'], true);
        $before = $this->forms->find($website);
        self::assertSame(3, \Kanboard\Plugin\Packet\Schema\VERSION);
        \Kanboard\Plugin\Packet\Schema\version_2($this->container['db']->getConnection());
        self::assertSame($before, $this->forms->find($website));

        $issued = $this->forms->createResend($input, true);
        $id = $issued['form_id'];
        $token = $issued['token'];
        self::assertMatchesRegularExpression('/^pkt_[0-9a-f]{64}$/', $token);
        $row = $this->container['db']->table('packet_forms')->eq('public_id', $id)->findOne();
        self::assertSame(hash('sha256', $token), $row['resend_token_hash']);
        $form = $this->forms->find($id);
        self::assertSame('resend', $form['type']);
        self::assertFalse($form['enabled']);
        self::assertArrayNotHasKey('resend_token_hash', $form);
        self::assertNull($this->forms->authenticatedResend($token));
        self::assertTrue($this->forms->enable($id));
        $form = $this->forms->find($id);
        self::assertTrue($form['enabled']);
        self::assertSame($form, $this->forms->authenticatedResend($token));
        self::assertNull($this->forms->authenticatedResend('pkt_'.str_repeat('0', 64)));
        self::assertSame(404, (new SubmissionService($this->container))->handle($id, '', 'application/x-www-form-urlencoded', '', fn () => '')['status']);
        $replacement = $this->forms->rotateResend($id);
        self::assertNull($this->forms->authenticatedResend($token));
        self::assertSame($form, $this->forms->authenticatedResend($replacement));
        $this->forms->disable($id);
        self::assertNull($this->forms->authenticatedResend($replacement));
        $this->expectException(\InvalidArgumentException::class);
        $this->forms->rotateResend($website);
    }

    private const MESSAGE = [
        'from' => 'Contact <hello@example.org>', 'to' => ['a@example.org', 'b@example.org'],
        'subject' => 'Quote', 'reply_to' => 'visitor@example.org', 'text' => "First\r\n# Hello",
        'html' => '<p>Fallback</p>', 'tags' => [['name' => 'source', 'value' => 'website']],
    ];

    private function issue(): array
    {
        \Kanboard\Plugin\Packet\Schema\version_2($this->container['db']->getConnection());
        $issued = $this->forms->createResend(['project_id' => $this->project, 'name' => 'Leads'], true);
        $this->forms->enable($issued['form_id']);
        return $issued;
    }

    private function send(string $token, array|string $message = self::MESSAGE, ?string $key = null, ?callable $reader = null, string $type = 'application/json; charset=utf-8'): array
    {
        return (new ResendService($this->container))->handle(
            'Bearer '.$token, $type, '192.0.2.1', $reader ?? fn () => is_array($message) ? json_encode($message) : $message, $key, 1234,
        );
    }

    public function testResendSendCreatesOneTaskForAllRecipients(): void
    {
        $issued = $this->issue();
        $result = $this->send($issued['token']);
        self::assertSame(200, $result['status']);
        self::assertSame(['id'], array_keys($result['body']));
        self::assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', $result['body']['id']);
        $form = $this->forms->find($issued['form_id']);
        $tasks = $this->container['db']->table('tasks')->findAll();
        self::assertCount(1, $tasks);
        $task = $tasks[0];
        self::assertSame('Leads', $task['title']);
        self::assertSame(0, (int) $task['creator_id']);
        foreach (['project_id', 'swimlane_id', 'column_id'] as $key) {
            self::assertSame($form[$key], (int) $task[$key]);
        }
        foreach (['Contact <hello@example.org>', 'a@example.org, b@example.org', 'Quote', 'visitor@example.org', "First\n    # Hello", 'website'] as $value) {
            self::assertStringContainsString($value, $task['description']);
        }
        self::assertStringNotContainsString('Fallback', $task['description']);
        $html = ['to' => 'sales@example.org', 'html' => '<p>Jane &amp; Joe</p><p>Need info</p>'] + self::MESSAGE;
        unset($html['text']);
        self::assertSame(200, $this->send($issued['token'], $html)['status']);
        $description = $this->container['db']->table('tasks')->desc('id')->findOneColumn('description');
        self::assertStringContainsString("Jane & Joe\n    Need info", $description);
    }

    public function testRejectsBadMailAndCredentialsBeforeCreatingTasks(): void
    {
        $issued = $this->issue();
        $token = $issued['token'];
        $read = false;
        $result = $this->send('invalid', reader: function () use (&$read) {
            $read = true;
            return '{}';
        });
        self::assertFalse($read);
        self::assertSame(401, $result['status']);
        self::assertSame(0, $this->container['db']->table('packet_rate_limits')->count());
        self::assertSame(415, $this->send($token, type: 'text/plain')['status']);
        foreach ([
            ['{', 400], [str_repeat('a', 16385), 413], [[], 422],
            [['from' => "a@example.org\nother"] + self::MESSAGE, 422],
            [['to' => ['bad']] + self::MESSAGE, 422],
            [['tags' => ['bad']] + self::MESSAGE, 422],
            [['subject' => []] + self::MESSAGE, 422],
            [['attachments' => [['path' => 'https://example.org']]] + self::MESSAGE, 422],
            [['text' => '', 'html' => ''] + self::MESSAGE, 422],
        ] as [$message, $status]) {
            $result = $this->send($token, $message);
            self::assertSame($status, $result['status']);
            self::assertSame($status, $result['body']['statusCode']);
            self::assertSame(['statusCode', 'name', 'message'], array_keys($result['body']));
        }
        $limited = $this->send($token);
        self::assertSame(429, $limited['status']);
        self::assertGreaterThan(0, $limited['retry']);
        self::assertSame(0, $this->container['db']->table('tasks')->count());
    }

    public function testRechecksTokenAndDestinationAfterReading(): void
    {
        $issued = $this->issue();
        $result = $this->send($issued['token'], reader: function () use ($issued, &$new) {
            $new = $this->forms->rotateResend($issued['form_id']);
            return json_encode(self::MESSAGE);
        });
        self::assertSame(401, $result['status']);
        $this->container['projectModel']->enablePublicAccess($this->project);
        self::assertSame(503, $this->send($new)['status']);
        self::assertSame(0, $this->container['db']->table('tasks')->count());
    }

    public function testResendRetryReplaysReceiptPerFormForOneDay(): void
    {
        $token = $this->issue()['token'];
        $first = $this->send($token, key: 'order/42');
        self::assertSame(200, $first['status']);
        self::assertSame($first, $this->send($token, key: 'order/42'));
        $conflict = $this->send($token, ['subject' => 'Changed'] + self::MESSAGE, 'order/42');
        self::assertSame(409, $conflict['status']);
        self::assertSame('invalid_idempotent_request', $conflict['body']['name']);
        self::assertSame(400, $this->send($token, key: str_repeat('x', 257))['status']);
        self::assertSame(1, $this->container['db']->table('tasks')->count());
        $other = $this->forms->createResend(['project_id' => $this->project, 'name' => 'Sales'], true);
        $this->forms->enable($other['form_id']);
        self::assertNotSame($first, $this->send($other['token'], key: 'order/42'));
        $this->container['db']->table('packet_resend_receipts')->update(['expires_at' => 1234]);
        self::assertNotSame($first, $this->send($token, key: 'order/42'));
        self::assertSame(3, $this->container['db']->table('tasks')->count());
    }

    public function testHtmlFallbackOnlyKeepsMessageContent(): void
    {
        $token = $this->issue()['token'];
        $message = [
            'html' => '<html><head><title>Preview</title><style>p{color:red}</style></head><body><p>Message</p><script>ignored()</script><br>Next line</body></html>',
            'headers' => ['X-Private' => 'redacted'],
            'bcc' => 'blind@example.org',
            'reply_to' => ['Jane <jane@example.org>'],
        ] + self::MESSAGE;
        unset($message['text']);
        self::assertSame(200, $this->send($token, $message)['status']);
        $description = $this->container['db']->table('tasks')->findOneColumn('description');
        self::assertStringContainsString('jane@example.org', $description);
        self::assertStringContainsString('Next line', $description);
        foreach (['Preview', 'color:red', 'ignored()', 'redacted', 'blind@example.org'] as $private) {
            self::assertStringNotContainsString($private, $description);
        }
    }

    public function testWebsiteDraftSettingsDoNotApplyToResend(): void
    {
        $id = $this->issue()['form_id'];
        $this->forms->disable($id);
        $this->forms->updateDraft($id, ['name' => 'Updated']);
        self::assertSame('Updated', $this->forms->find($id)['name']);
        $this->expectException(\InvalidArgumentException::class);
        $this->forms->updateDraft($id, ['origin' => 'https://example.org']);
    }
}
