<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Closure;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Packet\Controller\PacketSettingsController;
use Kanboard\Plugin\Packet\Model\FormStore;
use Kanboard\Plugin\Packet\Model\SubmissionService;
use Kanboard\Plugin\Packet\Plugin;
use KanboardTests\units\Base;

/** The MCP handlers. IntakeProcedureTest keeps the 1.1 cases unchanged, as the check that those results stay. */
final class McpFormsTest extends Base
{
    private const ORIGIN = 'https://site.example';
    private const FIELDS = "email|Email|email|required\nmessage|Message|textarea|optional";

    private FormStore $forms;
    private int $project;
    private int $other;
    private string $form;
    private string $foreign;
    /** @var array<string, Closure> */
    private array $handlers;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Packet\Schema\version_1($this->container['db']->getConnection());
        \Kanboard\Plugin\Packet\Schema\version_2($this->container['db']->getConnection());
        $plugin = new Plugin($this->container);
        $plugin->initialize();
        $this->handlers = $plugin->getMcpHandlers();
        $this->forms = new FormStore($this->container);
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Website']);
        $this->other = (int) $this->container['projectModel']->create(['name' => 'Hidden project']);
        $this->form = $this->create($this->project);
        $this->foreign = $this->create($this->other, 'Foreign form');
        $this->login('operator', Role::APP_ADMIN, Role::PROJECT_MEMBER);
    }

    // Kills: a missing session check, a missing membership check, or treating an app manager as a project manager.
    public function testEachToolChecksItsRoleOnEveryCall(): void
    {
        $callers = [
            'admin member' => [Role::APP_ADMIN, Role::PROJECT_MEMBER],
            'admin outside the project' => [Role::APP_ADMIN, null],
            'project manager' => [Role::APP_USER, Role::PROJECT_MANAGER],
            'app manager in the project' => [Role::APP_MANAGER, Role::PROJECT_MANAGER],
            'app manager only' => [Role::APP_MANAGER, Role::PROJECT_MEMBER],
            'member' => [Role::APP_USER, Role::PROJECT_MEMBER],
            'viewer' => [Role::APP_USER, Role::PROJECT_VIEWER],
            'outsider' => [Role::APP_USER, null],
            'no session' => null,
        ];
        $reads = ['listForms', 'validateForm'];
        $project = ['project_id' => $this->project];
        $form = $project + ['form_id' => $this->form];
        $resend = $this->forms->createResend($project + ['name' => 'Email'], true);
        $calls = [
            'listForms' => $project,
            'validateForm' => $project + ['name' => 'Contact', 'body' => 'email=a%40example.org'],
            'listFormDetails' => $project,
            'inspectForm' => $form,
            'createDraft' => $project + ['name' => 'New', 'origin' => self::ORIGIN, 'fields' => self::FIELDS],
            'updateDraft' => $form + ['name' => 'Renamed'],
            'createResend' => $project + ['name' => 'Mail'],
            'rotateResend' => $project + ['form_id' => $resend['form_id']],
            'enableForm' => $form,
            'disableForm' => $form,
        ];
        self::assertSame(array_keys($calls), array_keys($this->handlers));
        foreach ($callers as $who => $roles) {
            $_SESSION = [];
            if ($roles !== null) {
                $this->login(str_replace(' ', '-', $who), ...$roles);
            }
            $manager = in_array($who, ['admin member', 'project manager', 'app manager in the project'], true);
            $before = $this->snapshot();
            foreach ($calls as $handler => $args) {
                $allowed = $manager || (in_array($handler, $reads, true) && $roles !== null && $roles[1] !== null);
                self::assertSame($allowed, $this->allowed($handler, $args), "$who $handler");
            }
            if (!$manager) {
                self::assertSame($before, $this->snapshot(), $who);
            }
        }
    }

    // Kills: the project check dropped from the form lookup, or a refusal that tells an existing id from a wrong one.
    public function testAFormOfAnotherProjectAndAWrongIdAreRefusedAlike(): void
    {
        $before = $this->snapshot();
        $this->forms->update($this->foreign, ['enabled' => true]);
        foreach ([$this->foreign, str_repeat('0', 32), 'x', '', strtoupper($this->form), $this->form."\n"] as $id) {
            foreach (['inspectForm' => [], 'updateDraft' => ['name' => 'Taken'], 'enableForm' => [], 'disableForm' => []] as $handler => $args) {
                self::assertFalse($this->allowed($handler, ['project_id' => $this->project, 'form_id' => $id] + $args), "$handler $id");
            }
        }
        self::assertTrue($this->forms->find($this->foreign)['enabled']);
        $this->forms->update($this->foreign, ['enabled' => false]);
        self::assertSame($before, $this->snapshot());
        self::assertStringNotContainsString('Foreign', json_encode($this->handlers['listFormDetails'](['project_id' => $this->project])));
    }

    // Kills: an id left out of the list, or the list handing a member the ids.
    public function testListShowsFormsMadeInTheBrowserWithTheirIds(): void
    {
        $this->forms->update($this->form, ['enabled' => true]);
        self::assertSame([
            'forms' => [['form_id' => $this->form, 'name' => 'Contact', 'enabled' => true, 'origin' => self::ORIGIN]],
            'next_offset' => null,
        ], $this->handlers['listFormDetails'](['project_id' => $this->project]));
        self::assertSame([['name' => 'Contact', 'enabled' => true]], $this->handlers['listForms'](['project_id' => $this->project]));
    }

    // Kills: a missing default or ceiling, an off-by-one in next_offset, and an ignored offset.
    public function testListsAreBoundedAndPaged(): void
    {
        $row = $this->container['db']->table(FormStore::TABLE)->eq('public_id', $this->form)->findOne();
        for ($i = 1; $i <= 101; $i++) {
            $this->container['db']->table(FormStore::TABLE)->insert(['public_id' => sprintf('%032x', $i), 'name' => sprintf('Form %03d', $i)] + $row);
        }
        $names = static fn (array $forms): array => [count($forms), $forms[0]['name'] ?? null];
        foreach ([[[], 50, 'Contact', 50], [['limit' => 1], 1, 'Contact', 1], [['limit' => 100], 100, 'Contact', 100],
            [['limit' => 101], 100, 'Contact', 100], [['limit' => 50, 'offset' => 52], 50, 'Form 052', null],
            [['limit' => 49, 'offset' => 52], 49, 'Form 052', 101], [['offset' => 102], 0, null, null],
            [['limit' => -1, 'offset' => -1], 1, 'Contact', 1]] as [$page, $count, $first, $next]) {
            $args = ['project_id' => $this->project] + $page;
            $details = $this->handlers['listFormDetails']($args);
            self::assertSame([[$count, $first], $next], [$names($details['forms']), $details['next_offset']], json_encode($page));
            self::assertSame([$count, $first], $names($this->handlers['listForms']($args)), json_encode($page));
        }
        self::assertCount(102, $this->forms->summaries($this->project));
        self::assertTrue($this->handlers['validateForm'](['project_id' => $this->project, 'name' => 'Form 101', 'body' => 'email=a%40example.org'])['valid']);
    }

    // Kills: markup or a URL that differs from the settings page, and lost escaping.
    public function testInspectReturnsWhatTheSettingsPageShows(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://board.example/kb/']);
        $this->container['memoryCache']->flush();
        $this->forms->update($this->form, ['name' => 'Contact', 'origin' => self::ORIGIN, 'fields' => 'email|<Your> "mail" & \'name\'|email|required'."\nnote|Note|textarea|optional"]);
        $seen = $this->inspect();
        $example = <<<HTML
            <form method="post" action="{$this->escaped($seen['action_url'])}" accept-charset="UTF-8">
              <label>&lt;Your&gt; &quot;mail&quot; &amp; &#039;name&#039;
                <input type="email" name="email" required>
              </label>
              <label>Note
                <textarea name="note"></textarea>
              </label>
              <div hidden><input name="_intake_trap" autocomplete="off" tabindex="-1"></div>
              <button type="submit">Send</button>
            </form>
            HTML;
        self::assertSame($example, $seen['example_html']);
        self::assertStringStartsWith('https://board.example/kb/', $seen['action_url']);
        self::assertStringContainsString($this->form, $seen['action_url']);
        self::assertStringStartsWith('https://board.example/kb/', $seen['settings_url']);
        self::assertStringContainsString('PacketSettingsController', $seen['settings_url']);

        $page = $this->settingsPage();
        self::assertStringContainsString('value="'.$this->escaped($seen['action_url']).'"', $page);
        self::assertStringContainsString('>'.$this->escaped($example).'</textarea>', $page);
        self::assertStringContainsString($this->escaped('email | <Your> "mail" & \'name\' | email | required'."\n".'note | Note | textarea | optional'), $page);
    }

    // Kills: a key of the 1.1 result renamed or dropped, and a destination that is not the form's own.
    public function testInspectKeepsTheEarlierKeysAndNamesTheDestination(): void
    {
        $row = $this->forms->find($this->form);
        $seen = $this->inspect();
        self::assertSame($row, array_intersect_key($seen, $row));
        self::assertSame(['form_id', 'swimlane', 'column', 'destination_ok', 'action_url', 'example_html', 'settings_url'], array_keys(array_diff_key($seen, $row)));
        self::assertSame([$this->form, 'Default swimlane', 'Backlog', true], [$seen['form_id'], $seen['swimlane'], $seen['column'], $seen['destination_ok']]);
        $this->container['db']->table(FormStore::TABLE)->eq('public_id', $this->form)->update([
            'swimlane_id' => $this->container['swimlaneModel']->getFirstActiveSwimlaneId($this->other),
            'column_id' => (int) $this->container['columnModel']->getFirstColumnId($this->other),
        ]);
        $seen = $this->inspect();
        self::assertSame([null, null, false], [$seen['swimlane'], $seen['column'], $seen['destination_ok']]);
    }

    // Kills: destination_ok hard-coded, or blind to one of the states that refuse submissions.
    public function testInspectReportsADestinationThatRefusesSubmissions(): void
    {
        $lane = $this->forms->find($this->form)['swimlane_id'];
        self::assertTrue($this->inspect()['destination_ok']);
        $this->container['projectModel']->disable($this->project);
        self::assertFalse($this->inspect()['destination_ok']);
        $this->container['projectModel']->enable($this->project);
        $this->container['projectModel']->enablePublicAccess($this->project);
        self::assertFalse($this->inspect()['destination_ok']);
        $this->container['projectModel']->disablePublicAccess($this->project);
        $this->container['swimlaneModel']->disable($this->project, $lane);
        self::assertFalse($this->inspect()['destination_ok']);
    }

    // Kills: a lone argument ignored in silence, or one argument resetting the others.
    public function testUpdateDraftChangesOnlyWhatIsSent(): void
    {
        $column = (int) $this->container['columnModel']->create($this->project, 'Second');
        $lane = (int) $this->container['swimlaneModel']->create($this->project, 'Second lane');
        $fields = ['name' => ['label' => 'Your name', 'type' => 'text', 'required' => false]];
        $changes = [
            'name' => ['Support', 'Support'],
            'origin' => ['HTTPS://New.Example:443', 'https://new.example'],
            'fields' => ['name|Your name|text|optional', $fields],
            'swimlane_id' => [$lane, $lane],
            'column_id' => [$column, $column],
        ];
        foreach ($changes as $key => [$sent, $stored]) {
            $expected = [$key => $stored] + $this->forms->find($this->form);
            $result = $this->update([$key => $sent]);
            $row = $this->forms->find($this->form);
            self::assertEquals($expected, $row, $key);
            self::assertSame($row, array_intersect_key($result, $row));
            self::assertSame($this->inspect(), $result);
        }
    }

    // Kills: a field definition lost on its way through the line format when only the name changes.
    public function testARenameKeepsTheFieldsExactly(): void
    {
        $lines = "email|E-mail ünï <b>|email|required\nm_1-x|A  b|textarea|optional\nt|T|text|required";
        $this->update(['fields' => $lines]);
        $fields = $this->forms->find($this->form)['fields'];
        $this->update(['name' => 'Again']);
        self::assertSame($fields, $this->forms->find($this->form)['fields']);
    }

    // Kills: a validation skipped for drafts, a foreign destination accepted, and an empty call reported as done.
    public function testUpdateDraftRefusesBadValuesAndLeavesTheRow(): void
    {
        $before = $this->snapshot();
        $many = implode("\n", array_map(static fn (int $i): string => "f$i|F|text|optional", range(1, 17)));
        foreach ([[], ['enabled' => true], ['name' => ' '], ['name' => str_repeat('a', 101)], ['origin' => 'http://site.example'], ['origin' => 'https://site.example/path'],
            ['fields' => ''], ['fields' => 'email|Email|password|required'], ['fields' => $many], ['name' => 'Good', 'origin' => 'bad'],
            ['swimlane_id' => $this->forms->find($this->foreign)['swimlane_id']], ['column_id' => $this->forms->find($this->foreign)['column_id']],
            ['name' => 'Good', 'column_id' => 99999]] as $args) {
            try {
                $this->update($args);
                self::fail('Accepted '.json_encode($args));
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
            self::assertSame($before, $this->snapshot(), json_encode($args));
        }
        $this->update(['fields' => implode("\n", array_slice(explode("\n", $many), 0, 16))]);
        self::assertCount(16, $this->forms->find($this->form)['fields']);
    }

    // Kills: the check that the form is off.
    public function testAFormThatIsOnCannotBeEdited(): void
    {
        $this->forms->update($this->form, ['enabled' => true]);
        $before = $this->snapshot();
        foreach ([['name' => 'x'], ['origin' => 'https://evil.example'], ['column_id' => (int) $this->container['columnModel']->getFirstColumnId($this->project)]] as $args) {
            try {
                $this->update($args);
                self::fail('A live form was edited.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('turned on', $error->getMessage());
            }
        }
        self::assertSame($before, $this->snapshot());
    }

    // Kills: the check moved before the lock. The trigger turns the form on when the lock is taken.
    public function testAFormTurnedOnWhileTheLockIsAwaitedCannotBeEdited(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            self::markTestSkipped('The trigger follows the write that takes the SQLite lock.');
        }
        $this->container['db']->getConnection()->exec('CREATE TEMP TRIGGER person AFTER UPDATE ON projects BEGIN UPDATE packet_forms SET enabled = 1; END');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('turned on');
        $this->update(['origin' => 'https://evil.example']);
    }

    // Kills: a disable that leaves the endpoint open or touches other settings.
    public function testDisableStopsThePublicFormAndChangesNothingElse(): void
    {
        $this->forms->update($this->form, ['enabled' => true]);
        $row = $this->forms->find($this->form);
        self::assertSame(202, $this->submit());
        $args = ['project_id' => $this->project, 'form_id' => $this->form];
        $result = $this->handlers['disableForm']($args);
        self::assertSame(['form_id' => $this->form, 'name' => 'Contact', 'enabled' => false, 'already_disabled' => false, 'settings_url' => $this->inspect()['settings_url']], $result);
        self::assertSame(404, $this->submit());
        self::assertEquals(['enabled' => false] + $row, $this->forms->find($this->form));
        self::assertEquals(['already_disabled' => true] + $result, $this->handlers['disableForm']($args));
    }

    // Kills: a disable that first asks for a working destination. A closed project must not keep a form on.
    public function testDisableWorksWhenTheProjectIsClosed(): void
    {
        $this->forms->update($this->form, ['enabled' => true]);
        $this->container['projectModel']->disable($this->project);
        self::assertFalse($this->handlers['disableForm'](['project_id' => $this->project, 'form_id' => $this->form])['enabled']);
        self::assertFalse($this->forms->find($this->form)['enabled']);
    }

    // Kills: any handler that passes an enabled argument on.
    public function testNoOtherHandlerTurnsAnExistingFormOn(): void
    {
        $args = ['project_id' => $this->project, 'form_id' => $this->form, 'name' => 'Contact', 'origin' => self::ORIGIN,
            'fields' => self::FIELDS, 'body' => 'email=a%40example.org', 'enabled' => true, 'limit' => 5];
        $mail = $this->forms->createResend($args, true);
        $this->forms->update($mail['form_id'], ['enabled' => false]);
        foreach ($this->handlers as $action => $handler) {
            if ($action === 'enableForm') {
                continue;
            }
            $target = $action === 'rotateResend' ? ['form_id' => $mail['form_id']] + $args : $args;
            foreach ([true, '1', 1] as $enabled) {
                $handler(['enabled' => $enabled] + $target);
                self::assertFalse($this->forms->find($mail['form_id'])['enabled']);
                self::assertSame(0, $this->container['db']->table(FormStore::TABLE)->isNull('resend_token_hash')->eq('enabled', 1)->count());
            }
        }
    }

    // Kills: a read that writes, which a read-only token could then reach.
    public function testTheReadsWriteNothing(): void
    {
        $before = $this->snapshot();
        $args = ['project_id' => $this->project, 'form_id' => $this->form, 'name' => 'Contact', 'body' => 'email=a%40example.org'];
        foreach (['listForms', 'validateForm', 'listFormDetails', 'inspectForm'] as $read) {
            $this->handlers[$read]($args);
        }
        self::assertSame($before, $this->snapshot());
    }

    // Kills: a changed answer for a body at or over the limit of the public endpoint.
    public function testValidateKeepsTheBodyLimit(): void
    {
        $this->update(['fields' => "a|A|textarea|required\nb|B|textarea|optional"]);
        $body = 'a='.str_repeat('x', 8192).'&b=';
        $args = ['project_id' => $this->project, 'name' => 'Contact'];
        $body .= str_repeat('y', 16384 - strlen($body));
        self::assertSame(['valid' => true, 'errors' => []], $this->handlers['validateForm']($args + ['body' => $body]));
        self::assertSame(['valid' => false, 'errors' => ['_form' => 'malformed']], $this->handlers['validateForm']($args + ['body' => $body.'y']));
        self::assertSame(['valid' => false, 'errors' => ['_form' => 'not_found']], $this->handlers['validateForm'](['name' => 'Gone', 'body' => ''] + $args));
    }

    // Kills: the 1.1 answer to a bad draft turned into an error, or a refused draft that leaves an Inbox behind.
    public function testCreateDraftKeepsItsAnswerToBadInput(): void
    {
        $before = $this->snapshot();
        $input = ['project_id' => $this->project, 'name' => 'New', 'origin' => self::ORIGIN, 'fields' => self::FIELDS];
        self::assertSame(['created' => false, 'error' => 'Enter a form name and one valid website origin.'], $this->handlers['createDraft'](['origin' => 'nowhere'] + $input));
        self::assertFalse($this->handlers['createDraft']($input + ['swimlane_id' => 1])['created']);
        self::assertSame($before, $this->snapshot());
        $draft = $this->handlers['createDraft']($input);
        self::assertSame(['Inbox', 'Inbox', false], [$draft['swimlane'], $draft['column'], $draft['enabled']]);
        self::assertSame($draft, $this->handlers['inspectForm'](['project_id' => $this->project, 'form_id' => $draft['form_id']]));
    }

    private function create(int $project, string $name = 'Contact'): string
    {
        return $this->forms->create(['project_id' => $project, 'name' => $name, 'origin' => self::ORIGIN, 'fields' => self::FIELDS,
            'swimlane_id' => $this->container['swimlaneModel']->getFirstActiveSwimlaneId($project),
            'column_id' => (int) $this->container['columnModel']->getFirstColumnId($project)], false);
    }

    private function login(string $username, string $role, ?string $projectRole): void
    {
        $id = (int) $this->container['userModel']->create(['username' => $username, 'role' => $role]);
        if ($projectRole !== null) {
            $this->container['projectUserRoleModel']->addUser($this->project, $id, $projectRole);
        }
        $_SESSION['user'] = ['id' => $id, 'role' => $role, 'username' => $username, 'name' => '', 'email' => '', 'avatar_path' => '', 'language' => '', 'timezone' => ''];
    }

    private function allowed(string $handler, array $args): bool
    {
        try {
            $this->handlers[$handler]($args);
            return true;
        } catch (AccessDeniedException) {
            return false;
        }
    }

    private function update(array $args): array
    {
        return $this->handlers['updateDraft'](['project_id' => $this->project, 'form_id' => $this->form] + $args);
    }

    private function inspect(): array
    {
        return $this->handlers['inspectForm'](['project_id' => $this->project, 'form_id' => $this->form]);
    }

    private function submit(): int
    {
        return (new SubmissionService($this->container))->handle($this->form, self::ORIGIN,
            'application/x-www-form-urlencoded', '192.0.2.1', static fn (): string => 'email=a%40example.org')['status'];
    }

    private function settingsPage(): string
    {
        unset($this->container['request'], $this->container['response']);
        $this->container['request'] = new \Kanboard\Core\Http\Request($this->container, ['REQUEST_METHOD' => 'GET'], ['form_id' => $this->form]);
        $response = $this->createMock(\Kanboard\Core\Http\Response::class);
        $html = '';
        $response->method('html')->willReturnCallback(function (string $page) use (&$html): void {
            $html = $page;
        });
        $this->container['response'] = $response;
        (new PacketSettingsController($this->container))->edit();
        return $html;
    }

    private function escaped(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function snapshot(): array
    {
        return array_map(fn (string $table): array => $this->container['db']->table($table)->findAll(),
            ['packet_forms', 'packet_rate_limits', 'swimlanes', 'columns', 'tasks', 'projects', 'settings']);
    }

    public function testAgentsCanSetUpAndRotateResendWithoutExposingCredentialsOnReads(): void
    {
        $project = ['project_id' => $this->project];
        self::assertArrayHasKey('createResend', $this->handlers);
        $created = $this->handlers['createResend']($project + ['name' => 'Leads']);
        $args = $project + ['form_id' => $created['form_id']];
        self::assertSame('resend', $created['type']);
        self::assertFalse($created['enabled']);
        self::assertArrayNotHasKey('example_html', $created);
        self::assertStringContainsString('resend', $created['action_url']);
        $token = $created['token'];
        unset($created['token']);
        self::assertSame($created, $this->handlers['inspectForm']($args));
        self::assertArrayNotHasKey('resend_token_hash', $created);
        self::assertSame('resend', $this->handlers['listFormDetails']($project)['forms'][1]['type']);
        $input = $project + ['name' => 'Leads'];
        self::assertTrue($this->handlers['validateForm']($input + ['body' => '{"from":"from@example.org","to":"to@example.org","subject":"Hi","text":"Hello"}'])['valid']);
        self::assertFalse($this->handlers['validateForm']($input + ['body' => '{}'])['valid']);
        self::assertSame(0, $this->container['db']->table('tasks')->count());
        self::assertNull($this->forms->authenticatedResend($token));
        self::assertTrue($this->handlers['enableForm']($args)['enabled']);
        $replacement = $this->handlers['rotateResend']($args);
        self::assertNull($this->forms->authenticatedResend($token));
        self::assertNotNull($this->forms->authenticatedResend($replacement['token']));
        self::assertFalse($this->allowed('rotateResend', ['project_id' => $this->other] + $args));
        $this->handlers['disableForm']($args);
        self::assertNull($this->forms->authenticatedResend($replacement['token']));
        $this->login('builder', Role::APP_USER, Role::PROJECT_MEMBER);
        self::assertFalse($this->allowed('createResend', $input));
        self::assertFalse($this->allowed('rotateResend', $args));
    }
}
