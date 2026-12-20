<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Router;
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

    public function testCustomRouterAndResolvedSessionServiceKeepPacketSessionFree(): void
    {
        unset($this->container['router']);
        $custom = new class($this->container) extends Router {
            public bool $dispatched = false;

            public function dispatch(): void
            {
                $this->dispatched = true;
                parent::dispatch();
            }
        };
        $this->container['router'] = static fn () => $custom;
        self::assertSame($custom, $this->container['router']);
        $original = new SessionManager($this->container);
        $this->container['sessionManager'] = static fn () => $original;
        self::assertSame($original, $this->container['sessionManager']);

        $this->setRequest(['controller' => 'PacketSubmissionController', 'action' => 'submit', 'plugin' => 'Packet']);
        (new Plugin($this->container))->initialize();
        $this->container['router']->dispatch();
        self::assertTrue($custom->dispatched);
        self::assertSame('Packet', $this->container['router']->getPlugin());
        self::assertInstanceOf(IntakeSessionManager::class, $this->container['sessionManager']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testPreopenedSessionIsAbortedWithoutSavingAndPacketStaysUnavailable(): void
    {
        self::assertTrue(session_start());
        $id = session_id();
        $_SESSION = ['test-value' => 'original'];
        self::assertTrue(session_write_close());
        self::assertTrue(session_start());
        $_SESSION['test-value'] = 'changed in memory';

        try {
            (new IntakeSessionManager($this->container))->open();
            self::assertSame(PHP_SESSION_NONE, session_status());
            self::assertFalse(isset($this->container['packetSessionFree']));
            self::assertSame([], $_SESSION);

            session_id($id);
            self::assertTrue(session_start());
            self::assertSame('original', $_SESSION['test-value']);
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
        }
    }

    private function dispatch(array $query, bool $managerLoadsLast): SessionManager
    {
        $this->setRequest($query);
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

    private function setRequest(array $query): void
    {
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], $query, cookies: ['KB_SID' => 'existing-id']);
    }

    public function testResendEndpointIsSessionFree(): void
    {
        $this->container['route']->enable();
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/form-intake/resend/emails', 'PHP_SELF' => '/index.php',
        ]);
        (new Plugin($this->container))->initialize();
        $this->container['router']->dispatch();
        self::assertSame('resend', $this->container['router']->getAction());
        self::assertInstanceOf(IntakeSessionManager::class, $this->container['sessionManager']);
        self::assertTrue($this->container['applicationAuthorization']->isAllowed('PacketSubmissionController', 'resend', Role::APP_PUBLIC));
    }
}
