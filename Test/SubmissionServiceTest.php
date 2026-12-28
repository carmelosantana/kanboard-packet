<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Packet\Model\FormStore;
use Kanboard\Plugin\Packet\Model\SubmissionService;
use KanboardTests\units\Base;
use RuntimeException;

final class SubmissionServiceTest extends Base
{
    private FormStore $forms;
    private SubmissionService $service;
    private string $formId;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Packet\Schema\version_1($this->container['db']->getConnection());
        \Kanboard\Plugin\Packet\Schema\version_3($this->container['db']->getConnection());
        $project = (int) $this->container['projectModel']->create(['name' => 'Contact board']);
        $this->forms = new FormStore($this->container);
        $this->formId = $this->forms->create([
            'name' => 'Contact form',
            'origin' => 'https://website.example',
            'fields' => "reply|Reply address|email|required\nmessage|Message|textarea|required",
            'project_id' => $project,
        ], true);
        $this->forms->enable($this->formId);
        $this->service = new SubmissionService($this->container);
    }

    public function testNativeTaskAndOrdinaryEventsWithoutMentionNotification(): void
    {
        $events = [];
        foreach ([TaskModel::EVENT_CREATE, TaskModel::EVENT_CREATE_UPDATE, TaskModel::EVENT_USER_MENTION] as $eventName) {
            $this->dispatcher->addListener($eventName, function ($event) use (&$events, $eventName): void {
                $events[$eventName][] = $event['task']['id'];
            });
        }
        $config = $this->forms->find($this->formId);
        $user = (int) $this->container['userModel']->create(['username' => 'operator', 'notifications_enabled' => 1]);
        $this->container['projectUserRoleModel']->addUser($config['project_id'], $user, 'project-member');

        $message = "Hello @operator\n\nA URL and a task reference: https://example.org #123.";
        $result = $this->submit(http_build_query(['reply' => 'person@example.org', 'message' => $message]));
        self::assertSame(202, $result['status']);
        self::assertSame('https://website.example', $result['origin']);
        self::assertArrayNotHasKey('task_id', $result);
        $task = $this->container['db']->table(TaskModel::TABLE)->findOne();
        self::assertSame('Contact form', $task['title']);
        self::assertSame(0, (int) $task['creator_id']);
        foreach (['project_id', 'swimlane_id', 'column_id'] as $key) {
            self::assertSame($config[$key], (int) $task[$key]);
        }
        $rendered = $this->container['helper']->text->markdown($task['description']);
        self::assertStringContainsString('<pre><code>', $rendered);
        self::assertStringContainsString('Hello @operator', $rendered);
        self::assertStringNotContainsString('<a', $rendered);
        self::assertCount(1, $events[TaskModel::EVENT_CREATE]);
        self::assertCount(1, $events[TaskModel::EVENT_CREATE_UPDATE]);
        self::assertArrayNotHasKey(TaskModel::EVENT_USER_MENTION, $events);
    }

    /** Another plugin can follow the task it handed in. The website that sent the form never sees the number. */
    public function testTheCallerInThisProcessCanAskWhichTaskItWas(): void
    {
        self::assertSame(0, $this->service->taskId());
        $result = $this->submit('reply=person%40example.org&message=Hello');
        self::assertSame((int) $this->container['db']->table(TaskModel::TABLE)->findOneColumn('id'), $this->service->taskId());
        self::assertStringNotContainsString('task', json_encode($result));
        $this->submit('message=Hello');
        self::assertSame(0, $this->service->taskId(), 'a refused one has none');
        $this->submit('reply=person%40example.org&message=Hello&_intake_trap=filled');
        self::assertSame(0, $this->service->taskId(), 'and neither has a robot, although it is told all is well');
    }

    public function testDenialsDoNotCreateTasks(): void
    {
        $body = 'reply=person%40example.org&message=Hello';
        self::assertSame(403, $this->submit($body, '')['status']);
        self::assertSame(403, $this->submit($body, 'https://other.example')['status']);
        self::assertSame(415, $this->submit('{}', type: 'application/json')['status']);
        self::assertSame(413, $this->submit(str_repeat('x', 16385))['status']);
        self::assertSame(400, $this->submit('message=%ZZ')['status']);
        self::assertSame(422, $this->submit('message=Hello')['status']);
        self::assertSame(202, $this->submit($body.'&_intake_trap=filled')['status']);
        $this->forms->disable($this->formId);
        self::assertSame(404, $this->submit($body)['status']);
        self::assertSame(0, $this->container['db']->table(TaskModel::TABLE)->count());
    }

    public function testFinalPolicyUsesCurrentDestination(): void
    {
        $project = $this->forms->find($this->formId)['project_id'];
        $result = $this->service->handle(
            $this->formId, 'https://website.example', 'application/x-www-form-urlencoded', '192.0.2.1',
            function () use ($project): string {
                $this->container['projectModel']->enablePublicAccess($project);
                return 'reply=person%40example.org&message=Hello';
            }, 1200,
        );
        self::assertSame(503, $result['status']);
        self::assertSame(0, $this->container['db']->table(TaskModel::TABLE)->count());
    }

    public function testPostCommitFailureDoesNotTurnAnAcceptedTaskIntoARetry(): void
    {
        $this->dispatcher->addListener(TaskModel::EVENT_CREATE, static function (): void {
            throw new RuntimeException('internal diagnostic text');
        });
        $result = $this->submit('reply=person%40example.org&message=Hello');
        self::assertSame(202, $result['status']);
        self::assertSame(1, $this->container['db']->table(TaskModel::TABLE)->count());
    }

    public function testPrepareHookCanSetDefaultsButCannotReplacePacketOwnedFields(): void
    {
        $other = (int) $this->container['projectModel']->create(['name' => 'Other board']);
        $alternate = [
            'project_id' => $other,
            'swimlane_id' => $this->container['swimlaneModel']->getFirstActiveSwimlaneId($other),
            'column_id' => (int) $this->container['columnModel']->getFirstColumnId($other),
            'title' => 'Alternate title',
            'description' => 'Alternate description',
            'creator_id' => 1,
            'score' => 7,
        ];
        $this->container['hook']->on('model:task:creation:prepare', static function (array &$values) use ($alternate): void {
            $values = $alternate + $values;
        });
        self::assertSame(202, $this->submit('reply=person%40example.org&message=Hello')['status']);
        $task = $this->container['db']->table(TaskModel::TABLE)->findOne();
        $form = $this->forms->find($this->formId);
        foreach (['project_id', 'swimlane_id', 'column_id'] as $key) {
            self::assertSame($form[$key], (int) $task[$key]);
        }
        self::assertSame('Contact form', $task['title']);
        self::assertStringContainsString('Hello', $task['description']);
        self::assertSame(0, (int) $task['creator_id']);
        self::assertSame(7, (int) $task['score']);
    }

    public function testNotificationRunsOnlyForCommittedWebsiteTask(): void
    {
        $this->configureMail();
        $calls = [];
        $this->container['packetNotify'] = $this->container->protect(function (string $form, int $task, string $event) use (&$calls): void {
            $calls[] = [$form, $task, $event, $this->container['db']->getConnection()->inTransaction()];
            throw new RuntimeException('mail service unavailable');
        });
        $body = 'reply=person%40example.org&message=Hello';
        self::assertSame(422, $this->submit('message=Hello')['status']);
        self::assertSame(202, $this->submit($body.'&_intake_trap=spam')['status']);
        self::assertSame(202, $this->submit($body)['status']);
        $task = $this->container['db']->table(TaskModel::TABLE)->findOne();
        self::assertCount(1, $calls);
        self::assertSame([$this->formId, (int) $task['id'], false], [$calls[0][0], $calls[0][1], $calls[0][3]]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $calls[0][2]);
    }

    public function testAReusedTaskIdInTheSameSecondStillGetsANewEventId(): void
    {
        $this->configureMail();
        $calls = [];
        $this->container['packetNotify'] = $this->container->protect(static function (string $form, int $task, string $event) use (&$calls): void {
            $calls[] = [$task, $event];
        });
        $body = 'reply=person%40example.org&message=Hello';
        self::assertSame(202, $this->submit($body)['status']);
        $this->container['taskModel']->remove($calls[0][0]);
        self::assertSame(202, $this->submit($body)['status']);
        self::assertCount(2, $calls);
        if (DB_DRIVER === 'sqlite') {
            self::assertSame($calls[0][0], $calls[1][0], 'SQLite reuses the highest deleted id');
        }
        self::assertNotSame($calls[0][1], $calls[1][1], 'the key differs even when SQLite hands out the deleted task id again');
    }

    public function testNotificationsStopAtTheHourlyCapWhileTasksStillCommit(): void
    {
        $this->configureMail();
        $calls = 0;
        $this->container['packetNotify'] = $this->container->protect(static function () use (&$calls): void {
            ++$calls;
        });
        $notices = [];
        $this->container['packetLimitNotice'] = $this->container->protect(static function (string $form, int $window) use (&$notices): void {
            $notices[] = [$form, $window];
        });
        $limit = \Kanboard\Plugin\Packet\Model\RateLimiter::NOTIFY_LIMIT;
        for ($i = 0; $i <= $limit + 2; ++$i) {
            $result = $this->service->handle($this->formId, 'https://website.example', 'application/x-www-form-urlencoded',
                '192.0.2.1', static fn (): string => 'reply=person%40example.org&message=Hello', 3600 + $i * 60);
            self::assertSame(202, $result['status']);
        }
        self::assertSame($limit + 3, $this->container['db']->table(TaskModel::TABLE)->count());
        self::assertSame($limit, $calls);
        self::assertSame([[$this->formId, 3600]], $notices, 'one limit notice per form and window');
        $hits = $this->container['db']->getConnection()->query("SELECT bucket, hits FROM packet_notify_limits WHERE form_id = '*' ORDER BY bucket")->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame([-3 => 1, -2 => $limit], array_map('intval', $hits), 'the notice uses its own allowance, not the caps');

        $this->service->handle($this->formId, 'https://website.example', 'application/x-www-form-urlencoded',
            '192.0.2.1', static fn (): string => 'reply=person%40example.org&message=Hello', 7200);
        self::assertSame($limit + 1, $calls, 'the next hour sends again');
        self::assertCount(1, $notices);
    }

    public function testLimitNoticesStopAtTheAllFormsAllowanceAndAreLogged(): void
    {
        $lines = [];
        unset($this->container['logger']);
        $this->container['logger'] = new class($lines) extends \Psr\Log\AbstractLogger {
            public function __construct(private array &$lines) {}
            public function log($level, $message, array $context = []): void { $this->lines[] = (string) $message; }
        };
        $forms = [$this->formId];
        for ($i = 0; $i < 6; ++$i) {
            $project = (int) $this->container['projectModel']->create(['name' => 'Board '.$i]);
            $forms[] = $id = $this->forms->create([
                'name' => 'Form '.$i,
                'origin' => 'https://website.example',
                'fields' => "reply|Reply address|email|required\nmessage|Message|textarea|required",
                'project_id' => $project,
            ], true);
            $this->forms->enable($id);
        }
        $this->container['packetMailConfig'] = array_fill_keys($forms, ['to' => 'owner@example.org']);
        $this->container['packetNotify'] = $this->container->protect(static function (): void {});
        $notices = [];
        $this->container['packetLimitNotice'] = $this->container->protect(static function (string $form) use (&$notices): void {
            $notices[] = $form;
        });
        $limiter = new \Kanboard\Plugin\Packet\Model\RateLimiter($this->container['db']->getConnection());
        for ($i = 0; $i < \Kanboard\Plugin\Packet\Model\RateLimiter::NOTIFY_LIMIT; ++$i) {
            self::assertTrue($limiter->reserveNotification($forms[0], 3600));
            self::assertTrue($limiter->reserveNotification($forms[1], 3600));
        }

        foreach ($forms as $form) {
            $result = $this->service->handle($form, 'https://website.example', 'application/x-www-form-urlencoded',
                '192.0.2.1', static fn (): string => 'reply=person%40example.org&message=Hello', 3700);
            self::assertSame(202, $result['status']);
        }
        self::assertSame(array_slice($forms, 0, 5), $notices, 'at most 5 limit notices an hour across all forms');
        $skipped = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'Packet limit notice cap reached')));
        self::assertSame(['Packet limit notice cap reached for form '.$forms[5], 'Packet limit notice cap reached for form '.$forms[6]], $skipped);
    }

    public function testFormsMissingFromTheMailConfigUseNoQuotaAndQueueNoJob(): void
    {
        $this->container['packetMailConfig'] = [str_repeat('f', 32) => ['to' => 'other@example.org']];
        $calls = 0;
        $this->container['packetNotify'] = $this->container->protect(static function () use (&$calls): void {
            ++$calls;
        });
        $jobs = [];
        unset($this->container['queueManager']);
        $this->container['queueManager'] = new class($this->container, $jobs) extends \Kanboard\Core\Queue\QueueManager {
            public function __construct($container, private array &$jobs) { parent::__construct($container); }
            public function push(\Kanboard\Job\BaseJob $job) { $this->jobs[] = $job::class; return parent::push($job); }
        };
        self::assertSame(202, $this->submit('reply=person%40example.org&message=Hello')['status']);
        self::assertSame(0, $calls);
        self::assertNotContains(\Kanboard\Plugin\Packet\Job\FormNotificationJob::class, $jobs);
        self::assertSame(0, $this->container['db']->table('packet_rate_limits')->lt('bucket', -1)->count());
    }

    private function configureMail(): void
    {
        $this->container['packetMailConfig'] = [$this->formId => ['to' => 'owner@example.org']];
    }

    private function submit(string $body, string $origin = 'https://website.example', string $type = 'application/x-www-form-urlencoded'): array
    {
        return $this->service->handle($this->formId, $origin, $type, '192.0.2.1', static fn (): string => $body, 1200);
    }
}
