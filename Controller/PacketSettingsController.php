<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Packet\Http\IntakeRouter;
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

        $definitions = $form['fields'];
        $lines = [];
        foreach ($definitions as $key => $field) {
            $lines[] = implode(' | ', [$key, $field['label'], $field['type'], $field['required'] ? 'required' : 'optional']);
        }
        $form['fields'] = implode("\n", $lines);
        $action = $this->helper->url->to(IntakeRouter::CONTROLLER, 'submit', ['plugin' => 'Packet', 'form_id' => $form['public_id']], '', true);
        $this->formPage($form['project_id'], $form, $action, $this->htmlExample($action, $definitions));
    }

    public function save(): void
    {
        $this->requireAdmin();
        if (!$this->request->isPost() || !is_string($this->request->getRawValue('csrf_token'))) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $input = $this->request->getRawFormValues();
        $id = $input['public_id'] ?? '';
        $store = new FormStore($this->container);
        try {
            if (!is_string($id)) {
                throw new InvalidArgumentException('This form no longer exists.');
            }
            if ($id === '') {
                $id = $store->create($input, ($input['routing'] ?? null) === 'inbox');
                $message = 'Form created. Enable it when your website is ready.';
            } else {
                $input['enabled'] = ($input['enabled'] ?? null) === '1';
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
        $this->response->redirect($this->settingsUrl($id, $input['project_id'] ?? null));
    }

    private function formPage(int $projectId, array $values, string $action = '', string $example = ''): void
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

    private function htmlExample(string $action, array $definitions): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $lines = ['<form method="post" action="'.$escape($action).'" accept-charset="UTF-8">'];
        foreach ($definitions as $key => $field) {
            $required = $field['required'] ? ' required' : '';
            $name = ' name="'.$escape($key).'"';
            $lines[] = '  <label>'.$escape($field['label']);
            $lines[] = $field['type'] === 'textarea'
                ? '    <textarea'.$name.$required.'></textarea>'
                : '    <input type="'.$field['type'].'"'.$name.$required.'>';
            $lines[] = '  </label>';
        }
        $lines[] = '  <div hidden><input name="_intake_trap" autocomplete="off" tabindex="-1"></div>';
        $lines[] = '  <button type="submit">Send</button>';
        $lines[] = '</form>';
        return implode("\n", $lines);
    }

    private function page(string $template, array $values): void
    {
        $this->response->html($this->helper->layout->config('Packet:settings/'.$template, ['title' => 'Packet'] + $values));
    }

    private function settingsUrl(mixed $id = '', mixed $project = null): string
    {
        $params = ['plugin' => 'Packet'];
        if (is_string($id) && FormStore::validId($id)) {
            return $this->helper->url->to('PacketSettingsController', 'edit', $params + ['form_id' => $id]);
        }
        if (is_scalar($project) && ctype_digit((string) $project)) {
            return $this->helper->url->to('PacketSettingsController', 'create', $params + ['destination' => $project]);
        }
        return $this->helper->url->to('PacketSettingsController', 'index', $params);
    }

    private function requireAdmin(): void
    {
        if (!$this->userSession->isLogged() || !$this->userSession->isAdmin()) {
            throw new AccessForbiddenException();
        }
    }
}
