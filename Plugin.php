<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Packet\Http\IntakeRouter;
use Kanboard\Plugin\Packet\Model\IntakeProcedure;
use Kanboard\Plugin\Packet\Model\FormActions;
use Kanboard\Plugin\Packet\Model\FormNotification;
use Kanboard\Plugin\Packet\Model\MailConfig;

final class Plugin extends Base
{
    public function initialize(): void
    {
        $mailConfig = getenv('PACKET_MAIL_CONFIG');
        if (is_string($mailConfig) && $mailConfig !== '') {
            // Shared: the file is read once per PHP process, so a broken file logs one line, not one per job.
            $this->container['packetMailConfig'] = static fn ($c): array => MailConfig::load($mailConfig, $c['logger']);
            $container = $this->container;
            $this->container['packetNotify'] = $this->container->protect(static function (string $formId, int $taskId, int $createdAt) use ($container): void {
                (new FormNotification())->send($container['packetMailConfig'], $formId, $taskId, $createdAt);
            });
            $this->container['packetLimitNotice'] = $this->container->protect(static function (string $formId, int $window) use ($container): void {
                (new FormNotification())->sendLimitNotice($container['packetMailConfig'], $formId, $window);
            });
        }
        $router = $this->router;
        // Preserve dispatch behavior from any router already installed by another plugin.
        unset($this->container['router']);
        $this->container['router'] = new IntakeRouter($this->container, $router);
        $this->route->addRoute('form-intake/v1/:form_id', IntakeRouter::CONTROLLER, 'submit', 'Packet');
        $this->applicationAccessMap->add(IntakeRouter::CONTROLLER, 'submit', Role::APP_PUBLIC);
        $this->route->addRoute('form-intake/resend/emails', IntakeRouter::CONTROLLER, 'resend', 'Packet');
        $this->applicationAccessMap->add(IntakeRouter::CONTROLLER, 'resend', Role::APP_PUBLIC);
        foreach (['index', 'create', 'edit', 'save', 'enable', 'disable'] as $action) {
            $this->applicationAccessMap->add('PacketSettingsController', $action, Role::APP_ADMIN);
        }
        $this->hook->on('template:config:sidebar', ['template' => 'Packet:config/sidebar']);
        // Harbor's settings kit styles the admin pages; without Harbor the listener is never called.
        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            strcasecmp($controller, 'PacketSettingsController') === 0 && strcasecmp((string) $plugin, 'Packet') === 0 ? ['settings'] : []
        );
        if (isset($this->container['api'])) {
            $procedure = new IntakeProcedure($this->container);
            $this->api->getProcedureHandler()->withCallbackArray([
                'getFormIntakes' => $procedure->getFormIntakes(...),
                'getPacketForms' => $procedure->getPacketForms(...),
                'getPacketForm' => $procedure->getPacketForm(...),
                'validatePacketForm' => $procedure->validatePacketForm(...),
                'createPacketFormDraft' => $procedure->createPacketFormDraft(...),
                'updatePacketFormDraft' => $procedure->updatePacketFormDraft(...),
                'createResendIntake' => $procedure->createResendIntake(...),
                'rotateResendIntakeToken' => $procedure->rotateResendIntakeToken(...),
                'enablePacketForm' => $procedure->enablePacketForm(...),
                'disablePacketForm' => $procedure->disablePacketForm(...),
            ]);
        }
    }

    public function getMcpHandlers(): array
    {
        $forms = new FormActions($this->container);
        return [
            'listForms' => $forms->listForms(...),
            'validateForm' => $forms->validateForm(...),
            'listFormDetails' => $forms->listFormDetails(...),
            'inspectForm' => $forms->inspectForm(...),
            'createDraft' => $forms->createDraft(...),
            'updateDraft' => $forms->updateDraft(...),
            'createResend' => $forms->createResend(...),
            'rotateResend' => $forms->rotateResend(...),
            'enableForm' => $forms->enableForm(...),
            'disableForm' => $forms->disableForm(...),
        ];
    }

    public function getPluginName(): string { return 'Packet'; }
    public function getPluginVersion(): string { return '1.4.0'; }
    public function getPluginAuthor(): string { return 'Carmelo Santana'; }
    public function getPluginDescription(): string { return 'Accept website forms and Resend email submissions as Kanboard tasks.'; }
    public function getPluginHomepage(): string { return 'https://github.com/carmelosantana/kanboard-packet'; }
    public function getPluginLicense(): string { return 'MIT'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
