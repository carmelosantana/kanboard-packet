<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Packet\Http\IntakeRouter;
use Kanboard\Plugin\Packet\Model\IntakeProcedure;
use Kanboard\Plugin\Packet\Model\McpForms;

final class Plugin extends Base
{
    public function initialize(): void
    {
        $router = $this->router;
        // Preserve dispatch behavior from any router already installed by another plugin.
        unset($this->container['router']);
        $this->container['router'] = new IntakeRouter($this->container, $router);
        $this->route->addRoute('form-intake/v1/:form_id', IntakeRouter::CONTROLLER, 'submit', 'Packet');
        $this->applicationAccessMap->add(IntakeRouter::CONTROLLER, 'submit', Role::APP_PUBLIC);
        foreach (['index', 'create', 'edit', 'save'] as $action) {
            $this->applicationAccessMap->add('PacketSettingsController', $action, Role::APP_ADMIN);
        }
        $this->hook->on('template:config:sidebar', ['template' => 'Packet:config/sidebar']);
        // Harbor's settings kit styles the admin pages; without Harbor the listener is never called.
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            strcasecmp($controller, 'PacketSettingsController') === 0 && strcasecmp((string) $plugin, 'Packet') === 0 ? ['settings'] : []
        );
        if (isset($this->container['api'])) {
            $procedure = new IntakeProcedure($this->container);
            $this->api->getProcedureHandler()->withCallback('getFormIntakes', $procedure->getFormIntakes(...));
        }
    }

    public function getMcpHandlers(): array
    {
        $forms = new McpForms($this->container);
        return [
            'listForms' => $forms->listForms(...),
            'validateForm' => $forms->validateForm(...),
            'listFormDetails' => $forms->listFormDetails(...),
            'inspectForm' => $forms->inspectForm(...),
            'createDraft' => $forms->createDraft(...),
            'updateDraft' => $forms->updateDraft(...),
            'disableForm' => $forms->disableForm(...),
        ];
    }

    public function getPluginName(): string { return 'Packet'; }
    public function getPluginVersion(): string { return '1.2.0'; }
    public function getPluginAuthor(): string { return 'Carmelo Santana'; }
    public function getPluginDescription(): string { return 'Accept website form submissions as Kanboard tasks.'; }
    public function getPluginHomepage(): string { return 'https://github.com/carmelosantana/kanboard-packet'; }
    public function getPluginLicense(): string { return 'MIT'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
