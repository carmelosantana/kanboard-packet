<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\ProcedureHandler;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\Packet\Model\FormStore;
use Kanboard\Plugin\Packet\Model\IntakeProcedure;
use Kanboard\Plugin\Packet\Plugin;
use KanboardTests\units\Base;

final class IntakeProcedureTest extends Base
{
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        \Kanboard\Plugin\Packet\Schema\version_1($this->container['db']->getConnection());
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Packet RPC']);
        (new FormStore($this->container))->create([
            'name' => 'Contact',
            'origin' => 'https://site.example',
            'fields' => 'message|Message|textarea|required',
            'project_id' => $this->project,
        ], true);
    }

    public function testRegistersTheIntakeProcedures(): void
    {
        $handler = new class extends ProcedureHandler {
            public function names(): array
            {
                return array_keys($this->callbacks);
            }
        };
        $this->container['api'] = new Server(procedureHandler: $handler);
        (new Plugin($this->container))->initialize();
        self::assertSame([
            'getFormIntakes', 'getPacketForms', 'getPacketForm', 'validatePacketForm',
            'createPacketFormDraft', 'updatePacketFormDraft', 'createResendIntake', 'rotateResendIntakeToken',
            'enablePacketForm', 'disablePacketForm',
        ], $handler->names());
    }

    public function testDirectAndGroupMembersReceiveOnlyTheDocumentedKeys(): void
    {
        $direct = $this->authenticate('member');
        $this->container['projectUserRoleModel']->addUser($this->project, $direct, Role::PROJECT_MEMBER);
        self::assertSame([['name' => 'Contact', 'enabled' => false]], $this->read($this->project));

        $member = $this->authenticate('groupmember');
        $group = $this->container['groupModel']->create('Operators');
        $this->container['groupMemberModel']->addUser($group, $member);
        $this->container['projectGroupRoleModel']->addGroup($this->project, $group, Role::PROJECT_MEMBER);
        self::assertSame([['name' => 'Contact', 'enabled' => false]], $this->read($this->project));
    }

    public function testApplicationTokenIsDeniedEvenIfUserStateExists(): void
    {
        $id = $this->authenticate('member', 'jsonrpc');
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MEMBER);
        $this->expectException(AccessDeniedException::class);
        $this->read($this->project);
    }

    public function testNonmemberAdminCannotRead(): void
    {
        $this->authenticate('admin-test', role: Role::APP_ADMIN);
        $this->expectException(AccessDeniedException::class);
        $this->read($this->project);
    }

    public function testInactiveMemberCannotRead(): void
    {
        $id = $this->authenticate('inactive');
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MEMBER);
        $this->container['userModel']->disable($id);
        $this->expectException(AccessDeniedException::class);
        $this->read($this->project);
    }

    public function testPasswordCannotSubstituteForPersonalToken(): void
    {
        $id = $this->authenticate('member', password: 'password-instead-of-token');
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MEMBER);
        $this->expectException(AccessDeniedException::class);
        $this->read($this->project);
    }

    public function testMcpMembersCanListAndValidateDraftsWithoutSubmitting(): void
    {
        $id = $this->login('builder');
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MEMBER);
        $plugin = new Plugin($this->container);
        self::assertTrue(method_exists($plugin, 'getMcpHandlers'));
        $handlers = $plugin->getMcpHandlers();
        $project = ['project_id' => $this->project];
        self::assertSame([['name' => 'Contact', 'enabled' => false]], $handlers['listForms']($project));
        $input = $project + ['name' => 'Contact'];
        self::assertSame(['valid' => true, 'errors' => []], $handlers['validateForm']($input + ['body' => 'message=hello']));
        foreach (['' => 'required', 'message=x&extra=y' => 'unknown_field', 'message=x&message=y' => 'malformed',
            'message=x&_intake_trap=y' => 'honeypot'] as $body => $reason) {
            $result = $handlers['validateForm']($input + ['body' => $body]);
            self::assertFalse($result['valid']);
            self::assertContains($reason, $result['errors']);
        }
        self::assertSame(0, $this->container['db']->table('tasks')->count());
        $this->login('outsider');
        $this->expectException(AccessDeniedException::class);
        $handlers['listForms']($project);
    }

    public function testAdminMembersCanCreateAndInspectDisabledDrafts(): void
    {
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        self::assertArrayHasKey('createDraft', $handlers);
        $input = ['project_id' => $this->project, 'name' => 'Support', 'origin' => 'https://example.org',
            'fields' => 'email|Email|email|required'];
        $id = $this->login('manager', Role::APP_ADMIN);
        try {
            $handlers['createDraft']($input);
            self::fail('Membership required');
        } catch (AccessDeniedException) {
            self::assertCount(1, (new FormStore($this->container))->list($this->project));
        }
        $this->container['projectUserRoleModel']->addUser($this->project, $id, Role::PROJECT_MANAGER);
        $draft = $handlers['createDraft']($input);
        self::assertFalse($draft['enabled']);
        self::assertSame('email', $draft['fields']['email']['type']);
        self::assertSame($draft, $handlers['inspectForm'](['project_id' => $this->project, 'form_id' => $draft['public_id']]));
        self::assertSame(['email' => 'invalid'], $handlers['validateForm']($input + ['body' => 'email=wrong'])['errors']);
        $member = $this->login('member');
        $this->container['projectUserRoleModel']->addUser($this->project, $member, Role::PROJECT_MEMBER);
        $this->expectException(AccessDeniedException::class);
        $handlers['createDraft']($input);
    }

    private function login(string $username, string $role = Role::APP_USER): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $username, 'role' => $role]);
        $_SESSION['user'] = ['id' => $id, 'role' => $role, 'username' => $username];
        return $id;
    }

    private function read(int $project): array
    {
        return (new IntakeProcedure($this->container))->getFormIntakes($project);
    }

    private function authenticate(string $username, ?string $apiName = null, string $role = Role::APP_USER,
        string $password = 'test-personal-token'): int
    {
        $id = (int) $this->container['userModel']->create(['username' => $username, 'role' => $role]);
        $this->container['db']->table(UserModel::TABLE)->eq('id', $id)->update(['api_access_token' => 'test-personal-token']);
        $_SESSION['user'] = ['id' => $id, 'role' => $role, 'username' => $username];
        $api = $this->createStub(Server::class);
        $api->method('getUsername')->willReturn($apiName ?? $username);
        $api->method('getPassword')->willReturn($password);
        $this->container['api'] = $api;
        return $id;
    }

    public function testPersonalAdminTokenCanManageResendIntakes(): void
    {
        \Kanboard\Plugin\Packet\Schema\version_2($this->container['db']->getConnection());
        $admin = $this->authenticate('operator', role: Role::APP_ADMIN);
        $this->container['projectUserRoleModel']->addUser($this->project, $admin, Role::PROJECT_MEMBER);
        $api = new IntakeProcedure($this->container);
        self::assertTrue(method_exists($api, 'createResendIntake'));
        $created = $api->createResendIntake($this->project, 'Leads');
        $id = $created['form_id'];
        self::assertFalse($created['enabled']);
        self::assertCount(2, $api->getPacketForms($this->project)['forms']);
        self::assertArrayNotHasKey('token', $api->getPacketForm($this->project, $id));
        self::assertTrue($api->validatePacketForm($this->project, 'Leads', '{"from":"a@example.org","to":"b@example.org","subject":"Hi","text":"Hello"}')['valid']);
        self::assertNotSame($created['token'], $api->rotateResendIntakeToken($this->project, $id)['token']);
        self::assertFalse($api->disablePacketForm($this->project, $id)['enabled']);
        $member = $this->authenticate('other');
        $this->container['projectUserRoleModel']->addUser($this->project, $member, Role::PROJECT_MEMBER);
        $this->expectException(AccessDeniedException::class);
        $api->createResendIntake($this->project, 'Blocked');
    }

    public function testGroupManagerCanActivateOnlyWithMatchingConfirmation(): void
    {
        $user = $this->authenticate('manager');
        $group = $this->container['groupModel']->create('Editors');
        $this->container['groupMemberModel']->addUser($group, $user);
        $this->container['projectGroupRoleModel']->addGroup($this->project, $group, Role::PROJECT_MANAGER);
        $api = new IntakeProcedure($this->container);
        self::assertTrue(method_exists($api, 'createPacketFormDraft'));
        $draft = $api->createPacketFormDraft($this->project, 'Feedback', 'https://site.example', 'name|Name|text|required');
        $id = $draft['form_id'];
        self::assertFalse($draft['enabled']);
        self::assertSame('Feedback 2', $api->updatePacketFormDraft($this->project, $id, name: 'Feedback 2')['name']);
        try {
            $api->enablePacketForm($this->project, $id, 'wrong');
            self::fail('Expected confirmation');
        } catch (\InvalidArgumentException) {
            self::assertFalse($api->getPacketForm($this->project, $id)['enabled']);
        }
        self::assertTrue($api->enablePacketForm($this->project, $id, $id)['enabled']);
        self::assertFalse($api->disablePacketForm($this->project, $id)['enabled']);
        $this->container['projectModel']->enablePublicAccess($this->project);
        $this->expectException(\InvalidArgumentException::class);
        $api->enablePacketForm($this->project, $id, $id);
    }
}
