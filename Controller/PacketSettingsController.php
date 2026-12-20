<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Packet\Model\EmbedCode;
use Kanboard\Plugin\Packet\Model\FormDefinition;
use Kanboard\Plugin\Packet\Model\FormStore;
use RuntimeException;

final class PacketSettingsController extends BaseController
{
    public function index(): void
    {
        $this->requireAdmin();
        $forms = (new FormStore($this->container))->list();
        $projects = array_column($this->projectModel->getAll(), 'name', 'id');
        $this->page('index', [
            'forms' => $forms,
            'projects' => $projects,
            'choices' => $this->projectChoices(),
            'createUrl' => $this->helper->url->to('PacketSettingsController', 'create', ['plugin' => 'Packet']),
        ]);
    }

    public function create(): void
    {
        $this->requireAdmin();
        $projectId = $this->request->getStringParam('destination');
        $projects = $this->projectChoices();
        if (!(is_string($projectId) || is_int($projectId)) || !isset($projects[$projectId])) {
            $this->response->redirect($this->settingsUrl());
            return;
        }
        $this->formPage((int) $projectId, [
            'type' => $this->request->getStringParam('type') === 'resend' ? 'resend' : 'website',
            'fields' => "email | Reply email | email | required\nmessage | Message | textarea | required",
        ]);
    }

    public function edit(): void
    {
        $this->requireAdmin();
        $id = $this->request->getStringParam('form_id');
        $form = (new FormStore($this->container))->find(is_string($id) ? $id : '');
        if ($form === null) {
            $this->notFound();
            return;
        }

        if (FormStore::isResend($form)) {
            $this->resendPage($form);
            return;
        }
        $action = (new EmbedCode($this->container))->action($form['public_id']);
        $example = EmbedCode::html($action, $form['fields']);
        $form['fields'] = FormDefinition::lines($form['fields']);
        $this->formPage($form['project_id'], $form, $action, $example);
    }

    public function save(): void
    {
        $this->requireAdminPost();
        $input = $this->request->getRawFormValues();
        $id = $input['public_id'] ?? '';
        $store = new FormStore($this->container);
        try {
            if (!is_string($id)) {
                throw new InvalidArgumentException('This form no longer exists.');
            }
            if ($id === '' && ($input['type'] ?? '') === 'resend') {
                $issued = $store->createResend($input, ($input['routing'] ?? null) === 'inbox');
                $this->resendPage($store->find($issued['form_id']), $issued['token']);
                return;
            }
            if ($id !== '' && ($input['rotate'] ?? '') === '1') {
                $token = $store->rotateResend($id);
                $this->resendPage($store->find($id), $token);
                return;
            }
            if ($id === '') {
                $id = $store->create($input, ($input['routing'] ?? null) === 'inbox');
                $message = 'Form created. Review its destination and enable it when ready.';
            } else {
                unset($input['enabled']);
                if (!$store->update($id, $input)) {
                    throw new InvalidArgumentException('The form could not be saved.');
                }
                $message = 'Form settings saved.';
            }
            $this->flash->success(t($message));
        } catch (InvalidArgumentException $error) {
            $this->flash->failure(t($error->getMessage()));
        } catch (RuntimeException) {
            $this->flash->failure(t('The form could not be saved.'));
        }
        $this->response->redirect($this->settingsUrl($id, $input['project_id'] ?? null, ($input['type'] ?? '') === 'resend'));
    }

    public function enable(): void
    {
        $this->requireAdminPost();
        $input = $this->request->getRawFormValues();
        $id = $input['public_id'] ?? '';
        $confirm = $input['confirm'] ?? '';
        try {
            if (!is_string($id) || !FormStore::validId($id)) {
                throw new InvalidArgumentException('This form no longer exists.');
            }
            if (!is_string($confirm) || !hash_equals($id, $confirm)) {
                throw new InvalidArgumentException('Confirm that you reviewed this form before enabling submissions.');
            }
            if (!(new FormStore($this->container))->enable($id)) {
                throw new InvalidArgumentException('This form no longer exists.');
            }
            $this->flash->success(t('Form enabled.'));
        } catch (InvalidArgumentException $error) {
            $this->flash->failure(t($error->getMessage()));
        } catch (RuntimeException) {
            $this->flash->failure(t('The form could not be enabled.'));
        }
        $this->response->redirect($this->settingsUrl($id));
    }

    public function disable(): void
    {
        $this->requireAdminPost();
        $input = $this->request->getRawFormValues();
        $id = $input['public_id'] ?? '';
        try {
            if (!is_string($id) || !FormStore::validId($id) || !(new FormStore($this->container))->disable($id)) {
                throw new InvalidArgumentException('This form no longer exists.');
            }
            $this->flash->success(t('Form disabled.'));
        } catch (InvalidArgumentException $error) {
            $this->flash->failure(t($error->getMessage()));
        } catch (RuntimeException) {
            $this->flash->failure(t('The form could not be disabled.'));
        }
        $this->response->redirect($this->settingsUrl($id));
    }

    private function resendPage(array $form, ?string $token = null): void
    {
        $connection = (new EmbedCode($this->container))->resend();
        if ($token !== null) {
            $this->response->withHeader('Cache-Control', 'no-store');
            $connection['token'] = $token;
        }
        $this->formPage($form['project_id'], $form, connection: $connection);
    }

    private function formPage(int $projectId, array $values, string $action = '', string $example = '', array $connection = []): void
    {
        $lanes = $this->swimlaneModel->getList($projectId, false, true);
        $columns = $this->columnModel->getList($projectId);
        if (isset($values['swimlane_id']) && !isset($lanes[$values['swimlane_id']])) {
            $lanes[$values['swimlane_id']] = t('Current swimlane is unavailable');
        }
        if (isset($values['column_id']) && !isset($columns[$values['column_id']])) {
            $columns[$values['column_id']] = t('Current column is unavailable');
        }
        $values['project_id'] = $projectId;
        $this->page('form', [
            'values' => $values,
            'projectName' => $this->projectModel->getById($projectId)['name'] ?? '',
            'lanes' => [0 => t('Select a swimlane')] + $lanes,
            'columns' => [0 => t('Select a column')] + $columns,
            'action' => $action,
            'example' => $example,
            'connection' => $connection,
        ]);
    }

    private function projectChoices(): array
    {
        $choices = [];
        foreach ($this->projectModel->getAllByStatus(1) as $project) {
            if (!(bool) $project['is_public']) {
                $choices[$project['id']] = $project['name'];
            }
        }
        return $choices;
    }

    private function page(string $template, array $values): void
    {
        $this->response->html($this->helper->layout->config('Packet:settings/'.$template, ['title' => 'Packet'] + $values));
    }

    private function settingsUrl(mixed $id = '', mixed $project = null, bool $resend = false): string
    {
        $params = ['plugin' => 'Packet'];
        if (is_string($id) && FormStore::validId($id)) {
            return $this->helper->url->to('PacketSettingsController', 'edit', $params + ['form_id' => $id]);
        }
        if (is_scalar($project) && ctype_digit((string) $project)) {
            return $this->helper->url->to('PacketSettingsController', 'create', $params + ['destination' => $project, 'type' => $resend ? 'resend' : 'website']);
        }
        return $this->helper->url->to('PacketSettingsController', 'index', $params);
    }

    private function requireAdminPost(): void
    {
        $this->requireAdmin();
        if (!$this->request->isPost() || !is_string($this->request->getRawValue('csrf_token'))) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    private function requireAdmin(): void
    {
        if (!$this->userSession->isLogged() || !$this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
    }
}
