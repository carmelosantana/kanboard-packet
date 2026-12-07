<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Packet\Controller\PacketSettingsController;
use Kanboard\Plugin\Packet\Plugin;
use KanboardTests\units\Base;

final class IntakeSettingsTest extends Base
{
    public function testAdminRoutesAreMappedAndOrdinaryUsersCannotRead(): void
    {
        (new Plugin($this->container))->initialize();
        self::assertTrue($this->container['applicationAuthorization']->isAllowed('PacketSettingsController', 'index', Role::APP_ADMIN));
        self::assertFalse($this->container['applicationAuthorization']->isAllowed('PacketSettingsController', 'index', Role::APP_USER));
        $this->expectException(AccessForbiddenException::class);
        (new PacketSettingsController($this->container))->index();
    }

    public function testAdminSaveRejectsGetBeforeReadingTheForm(): void
    {
        $this->setAdminRequest('GET');
        $this->expectException(AccessForbiddenException::class);
        (new PacketSettingsController($this->container))->save();
    }

    public function testAdminSaveRequiresTheCoreCsrfToken(): void
    {
        $this->setAdminRequest('POST');
        $this->expectException(AccessForbiddenException::class);
        (new PacketSettingsController($this->container))->save();
    }

    private function setAdminRequest(string $method): void
    {
        $_SESSION['user'] = ['role' => Role::APP_ADMIN, 'id' => 1];
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $method], post: ['csrf_token' => 'invalid']);
    }
}
