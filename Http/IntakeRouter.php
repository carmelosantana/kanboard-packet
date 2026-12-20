<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Http;

use Kanboard\Core\Http\Router;
use Pimple\Container;

final class IntakeRouter extends Router
{
    public const CONTROLLER = 'PacketSubmissionController';

    public function __construct(Container $container, private readonly Router $delegate)
    {
        parent::__construct($container);
    }

    public function dispatch(): void
    {
        $this->delegate->dispatch();
        if ($this->getPlugin() === 'Packet' && $this->getController() === self::CONTROLLER && in_array($this->getAction(), ['submit', 'resend'], true)) {
            ini_set('display_errors', '0');
            // Bootstrap looks up this service after dispatch. Replace it on this route only,
            // even if another plugin resolved and froze the original service at initialization.
            unset($this->container['sessionManager']);
            $this->container['sessionManager'] = new IntakeSessionManager($this->container);
        }
    }

    public function getPlugin() { return $this->delegate->getPlugin(); }
    public function getController() { return $this->delegate->getController(); }
    public function getAction() { return $this->delegate->getAction(); }
    public function getPath() { return $this->delegate->getPath(); }
    public function sanitize($value, $default = '') { return $this->delegate->sanitize($value, $default); }
}
