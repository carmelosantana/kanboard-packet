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

    public function testRegistersOnlyTheIntakeReadProcedure(): void
    {
        $handler = new class extends ProcedureHandler {
            public function names(): array
            {
                return array_keys($this->callbacks);
            }
        };
        $this->container['api'] = new Server(procedureHandler: $handler);
        (new Plugin($this->container))->initialize();
        self::assertSame(['getFormIntakes'], $handler->names());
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
        $api = $this->createMock(Server::class);
        $api->method('getUsername')->willReturn($apiName ?? $username);
        $api->method('getPassword')->willReturn($password);
        $this->container['api'] = $api;
        return $id;
    }
}
