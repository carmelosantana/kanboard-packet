<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Http;

use Kanboard\Core\Http\Router;
use Pimple\Exception\FrozenServiceException;

final class IntakeRouter extends Router
{
    public const CONTROLLER = 'PacketSubmissionController';

    public function dispatch(): void
    {
        parent::dispatch();
        if ($this->getPlugin() === 'Packet' && $this->getController() === self::CONTROLLER && $this->getAction() === 'submit') {
            ini_set('display_errors', '0');
            // Dispatch follows plugin initialization. Another plugin can configure its own manager first.
            try {
                $this->container['sessionManager'] = new IntakeSessionManager($this->container);
            } catch (FrozenServiceException) {
                // The controller refuses intake if its session-free boundary could not be installed.
            }
        }
    }
}
