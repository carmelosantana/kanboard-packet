<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Core\Session\SessionManager;
use Kanboard\Plugin\Packet\Http\IntakeSessionManager;
use Kanboard\Plugin\Packet\Plugin;
use KanboardTests\units\Base;

final class PublicAccessTest extends Base
{
    public function testOnlyPacketSubmissionBypassesTheSessionManager(): void
    {
        $this->dispatch([
            'controller' => 'PacketSubmissionController',
            'action' => 'submit',
            'plugin' => 'Packet',
        ], true);
        $manager = $this->container['sessionManager'];
        self::assertInstanceOf(IntakeSessionManager::class, $manager);
        $manager->open();
        self::assertFalse($this->container['userSession']->isLogged());
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
        self::assertTrue($this->container['applicationAuthorization']->isAllowed('PacketSubmissionController', 'submit', Role::APP_PUBLIC));
        self::assertFalse($this->container['applicationAuthorization']->isAllowed('PacketSettingsController', 'index', Role::APP_PUBLIC));
    }

    public function testOtherRoutesRetainAPluginSessionManager(): void
    {
        $expected = $this->dispatch([
            'controller' => 'GitAuthzController',
            'action' => 'authz',
            'plugin' => 'GitHost',
        ], false);
        self::assertSame($expected, $this->container['sessionManager']);
    }

    private function dispatch(array $query, bool $managerLoadsLast): SessionManager
    {
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], $query, cookies: ['KB_SID' => 'existing-id']);
        $other = new SessionManager($this->container);
        if (!$managerLoadsLast) {
            $this->container['sessionManager'] = $other;
        }
        (new Plugin($this->container))->initialize();
        if ($managerLoadsLast) {
            $this->container['sessionManager'] = $other;
        }
        $this->container['router']->dispatch();
        return $other;
    }
}
