<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Packet\Controller\PacketSettingsController;
use Kanboard\Plugin\Packet\Model\FormStore;
use Kanboard\Plugin\Packet\Plugin;
use KanboardTests\units\Base;

final class IntakeSettingsTest extends Base
{
    public function testAdminRoutesAreMappedAndOrdinaryUsersCannotRead(): void
    {
        (new Plugin($this->container))->initialize();
        foreach (['index', 'create', 'edit', 'save', 'enable', 'disable'] as $action) {
            self::assertTrue($this->container['applicationAuthorization']->isAllowed('PacketSettingsController', $action, Role::APP_ADMIN), $action);
            self::assertFalse($this->container['applicationAuthorization']->isAllowed('PacketSettingsController', $action, Role::APP_USER), $action);
            self::assertFalse($this->container['applicationAuthorization']->isAllowed('PacketSettingsController', $action, Role::APP_PUBLIC), $action);
        }
        $this->expectException(AccessForbiddenException::class);
        (new PacketSettingsController($this->container))->index();
    }

    public function testAdminMutationsRejectGetBeforeReadingTheForm(): void
    {
        foreach (['save', 'enable', 'disable'] as $action) {
            $this->setAdminRequest('GET');
            try {
                (new PacketSettingsController($this->container))->{$action}();
                self::fail("$action accepted GET");
            } catch (AccessForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAdminMutationsRequireTheCoreCsrfToken(): void
    {
        foreach (['save', 'enable', 'disable'] as $action) {
            $this->setAdminRequest('POST');
            try {
                (new PacketSettingsController($this->container))->{$action}();
                self::fail("$action accepted invalid CSRF token");
            } catch (AccessForbiddenException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSettingsResendCreateStartsDisabledAndShowsActivationForm(): void
    {
        [$store, $project] = $this->installSchema();
        $html = '';
        $headers = [];
        $this->captureResponse($html, $headers);
        $this->setValidAdminPost([
            'project_id' => (string) $project,
            'public_id' => '',
            'type' => 'resend',
            'name' => 'Sales inbox',
            'routing' => 'inbox',
        ]);

        (new PacketSettingsController($this->container))->save();

        $forms = $store->list($project);
        self::assertCount(1, $forms);
        $form = $forms[0];
        self::assertSame('resend', $form['type']);
        self::assertFalse($form['enabled']);
        self::assertSame('no-store', $headers['Cache-Control'] ?? null);
        self::assertMatchesRegularExpression('/pkt_[0-9a-f]{64}/', $html);
        self::assertStringNotContainsString('starts accepting requests immediately', $html);
        self::assertStringContainsString('action=enable', $html);
        self::assertStringContainsString('name="confirm" value="'.$form['public_id'].'"', $html);
    }

    public function testSettingsSaveNeverEnablesOrDisablesExistingForms(): void
    {
        [$store, $project] = $this->installSchema();
        $id = $store->create([
            'name' => 'Contact',
            'origin' => 'https://www.example.org',
            'fields' => 'email|Reply email|email|required',
            'project_id' => $project,
        ], true);
        $form = $store->find($id);
        $redirects = [];
        $this->captureRedirect($redirects);

        // Attempt to enable through ordinary settings save must leave form disabled.
        $this->setValidAdminPost([
            'project_id' => (string) $project,
            'public_id' => $id,
            'name' => 'Renamed contact',
            'origin' => 'https://www.example.org',
            'fields' => 'email|Reply email|email|required',
            'swimlane_id' => (string) $form['swimlane_id'],
            'column_id' => (string) $form['column_id'],
            'enabled' => '1',
        ]);
        (new PacketSettingsController($this->container))->save();
        self::assertSame('Renamed contact', $store->find($id)['name']);
        self::assertFalse($store->find($id)['enabled']);

        // Enable explicitly, then save settings without enabled field: must remain enabled.
        self::assertTrue($store->enable($id));
        $this->setValidAdminPost([
            'project_id' => (string) $project,
            'public_id' => $id,
            'name' => 'Still live',
            'origin' => 'https://www.example.org',
            'fields' => 'email|Reply email|email|required',
            'swimlane_id' => (string) $form['swimlane_id'],
            'column_id' => (string) $form['column_id'],
        ]);
        (new PacketSettingsController($this->container))->save();
        self::assertSame('Still live', $store->find($id)['name']);
        self::assertTrue($store->find($id)['enabled']);
        self::assertCount(2, $redirects);
    }

    public function testSettingsEnableRequiresExplicitFormIdConfirmationAndDisableWorks(): void
    {
        [$store, $project] = $this->installSchema();
        $issued = $store->createResend(['project_id' => $project, 'name' => 'Leads'], true);
        $id = $issued['form_id'];
        $redirects = [];
        $this->captureRedirect($redirects);

        foreach ([null, '', '1', str_repeat('0', 32), [$id]] as $badConfirm) {
            $post = ['public_id' => $id];
            if ($badConfirm !== null) {
                $post['confirm'] = $badConfirm;
            }
            $this->setValidAdminPost($post);
            (new PacketSettingsController($this->container))->enable();
            self::assertFalse($store->find($id)['enabled']);
        }

        $this->setValidAdminPost(['public_id' => $id, 'confirm' => $id]);
        (new PacketSettingsController($this->container))->enable();
        self::assertTrue($store->find($id)['enabled']);

        // Closing the project still allows disabling via settings.
        $this->container['projectModel']->disable($project);
        $this->setValidAdminPost(['public_id' => $id]);
        (new PacketSettingsController($this->container))->disable();
        self::assertFalse($store->find($id)['enabled']);
    }

    private function installSchema(): array
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        \Kanboard\Plugin\Packet\Schema\version_1($pdo);
        \Kanboard\Plugin\Packet\Schema\version_2($pdo);
        $project = (int) $this->container['projectModel']->create(['name' => 'Intake settings']);
        return [new FormStore($this->container), $project];
    }

    private function captureResponse(string &$html, array &$headers): void
    {
        unset($this->container['response']);
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(function (string $body) use (&$html): void {
            $html = $body;
        });
        $response->method('withHeader')->willReturnCallback(function (string $name, string $value) use (&$headers, $response): Response {
            $headers[$name] = $value;
            return $response;
        });
        $this->container['response'] = $response;
    }

    private function captureRedirect(array &$redirects): void
    {
        unset($this->container['response']);
        $response = $this->createMock(Response::class);
        $response->method('redirect')->willReturnCallback(function (string $url) use (&$redirects): void {
            $redirects[] = $url;
        });
        $this->container['response'] = $response;
    }

    private function setValidAdminPost(array $post): void
    {
        $_SESSION['user'] = $this->container['userModel']->getById(1);
        $csrf = $this->container['token']->getCSRFToken();
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], post: $post + ['csrf_token' => $csrf]);
    }

    private function setAdminRequest(string $method): void
    {
        $_SESSION['user'] = ['role' => Role::APP_ADMIN, 'id' => 1];
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $method], post: ['csrf_token' => 'invalid']);
    }
}
