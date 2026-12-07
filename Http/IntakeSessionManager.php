<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Http;

use Kanboard\Core\Session\SessionManager;

final class IntakeSessionManager extends SessionManager
{
    public function open(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            // An already-open session cannot meet the intake boundary. Discard changes before
            // middleware can use its state, and let the controller return its fixed 503 response.
            session_abort();
            $_SESSION = [];
            return;
        }

        $_SESSION = [];
        $this->container['packetSessionFree'] = !filter_var(ini_get('session.auto_start'), FILTER_VALIDATE_BOOLEAN);
    }
}
