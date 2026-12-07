<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Http;

use Kanboard\Core\Session\SessionManager;

final class IntakeSessionManager extends SessionManager
{
    public function open(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            $this->container['packetSessionFree'] = true;
        }
    }
}
