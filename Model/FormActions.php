<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

/** Shared actions after transport authentication. Check role and project on every call. */
final class FormActions extends Base
{
    public function listForms(array $args): array
    {
        return (new FormStore($this->container))->summaries($this->project($args), ...self::page($args));
    }

    public function validateForm(array $args): array
    {
        $forms = (new FormStore($this->container))->list($this->project($args));
        $matches = array_values(array_filter($forms, static fn (array $form): bool => $form['name'] === $args['name']));
        if (count($matches) !== 1) {
            return ['valid' => false, 'errors' => ['_form' => $matches ? 'ambiguous_name' : 'not_found']];
        }
        if (FormStore::isResend($matches[0])) {
            return ResendMessage::validate($args['body']);
        }
        try {
            $posted = SubmissionFields::decode($args['body']);
        } catch (InvalidArgumentException) {
            return ['valid' => false, 'errors' => ['_form' => 'malformed']];
        }
        if (($posted[SubmissionFields::TRAP] ?? '') !== '') {
            return ['valid' => false, 'errors' => ['_form' => 'honeypot']];
        }
        $errors = SubmissionFields::validate($matches[0]['fields'], $posted)['errors'];
        return ['valid' => $errors === [], 'errors' => $errors];
    }

    public function listFormDetails(array $args): array
    {
        $project = $this->managedProject($args);
        [$limit, $offset] = self::page($args);
        $forms = (new FormStore($this->container))->list($project, $limit + 1, $offset);
        return [
            'forms' => array_map(static fn (array $form): array => [
                'form_id' => $form['public_id'],
                'name' => $form['name'],
                'enabled' => $form['enabled'],
                ...(FormStore::isResend($form) ? ['type' => 'resend'] : ['origin' => $form['origin']]),
            ], array_slice($forms, 0, $limit)),
            'next_offset' => count($forms) > $limit ? $offset + $limit : null,
        ];
    }

    public function inspectForm(array $args): array
    {
        $form = $this->form($args);
        $lane = $this->swimlaneModel->getById($form['swimlane_id']) ?? [];
        $column = $this->columnModel->getById($form['column_id']) ?? [];
        $embed = new EmbedCode($this->container);
        if (FormStore::isResend($form)) {
            $connection = $embed->resend();
        } else {
            $action = $embed->action($form['public_id']);
            $connection = ['action_url' => $action, 'example_html' => EmbedCode::html($action, $form['fields'])];
        }
        return $form + [
            'form_id' => $form['public_id'],
            'swimlane' => (int) ($lane['project_id'] ?? 0) === $form['project_id'] ? $lane['name'] : null,
            'column' => (int) ($column['project_id'] ?? 0) === $form['project_id'] ? $column['title'] : null,
            'destination_ok' => (new FormStore($this->container))->destination($form['project_id'], $form['swimlane_id'], $form['column_id']),
            ...$connection,
            'settings_url' => $this->settingsUrl($form['public_id']),
        ];
    }

    public function createDraft(array $args): array
    {
        $project = $this->managedProject($args);
        $store = new FormStore($this->container);
        $inbox = !isset($args['swimlane_id']) && !isset($args['column_id']);
        try {
            $id = $store->create($args, $inbox);
        } catch (InvalidArgumentException $error) {
            return ['created' => false, 'error' => $error->getMessage()];
        }
        return $this->inspectForm(['project_id' => $project, 'form_id' => $id]);
    }

    public function updateDraft(array $args): array
    {
        $form = $this->form($args);
        if (!(new FormStore($this->container))->updateDraft($form['public_id'], $args)) {
            throw new AccessDeniedException();
        }
        return $this->inspectForm($args);
    }

    public function createResend(array $args): array
    {
        $project = $this->managedProject($args);
        $inbox = !isset($args['swimlane_id']) && !isset($args['column_id']);
        try {
            $issued = (new FormStore($this->container))->createResend($args, $inbox, enabled: false);
        } catch (InvalidArgumentException $error) {
            return ['created' => false, 'error' => $error->getMessage()];
        }
        return ['token' => $issued['token']] + $this->inspectForm(['project_id' => $project, 'form_id' => $issued['form_id']]);
    }

    public function rotateResend(array $args): array
    {
        $form = $this->form($args);
        $token = (new FormStore($this->container))->rotateResend($form['public_id']);
        return ['token' => $token] + $this->inspectForm($args);
    }

    /** McpServer verifies confirm before dispatch. IntakeProcedure checks it for JSON-RPC. */
    public function enableForm(array $args): array
    {
        $form = $this->form($args);
        if (!(new FormStore($this->container))->update($form['public_id'], ['enabled' => true])) {
            throw new AccessDeniedException();
        }
        return $this->inspectForm($args);
    }

    public function disableForm(array $args): array
    {
        $form = $this->form($args);
        if (!(new FormStore($this->container))->update($form['public_id'], ['enabled' => false])) {
            throw new AccessDeniedException();
        }
        return [
            'form_id' => $form['public_id'],
            'name' => $form['name'],
            'enabled' => false,
            'already_disabled' => !$form['enabled'],
            'settings_url' => $this->settingsUrl($form['public_id']),
        ];
    }

    /** Resolve a form within the project the caller manages. */
    private function form(array $args): array
    {
        $project = $this->managedProject($args);
        $form = (new FormStore($this->container))->find($args['form_id']);
        if ($form === null || $form['project_id'] !== $project) {
            throw new AccessDeniedException();
        }
        return $form;
    }

    private function settingsUrl(string $id): string
    {
        return $this->helper->url->to('PacketSettingsController', 'edit', ['plugin' => 'Packet', 'form_id' => $id], '', true);
    }

    /** @return array{int, int} limit and offset */
    private static function page(array $args): array
    {
        return [min(100, max(1, $args['limit'] ?? 50)), max(0, $args['offset'] ?? 0)];
    }

    private function managedProject(array $args): int
    {
        $project = $this->project($args);
        if (!$this->userSession->isAdmin()
            && $this->projectUserRoleModel->getUserRole($project, (int) $this->userSession->getId()) !== Role::PROJECT_MANAGER) {
            throw new AccessDeniedException();
        }
        return $project;
    }

    private function project(array $args): int
    {
        $id = $args['project_id'];
        $user = (int) $this->userSession->getId();
        if ($user < 1 || !$this->projectPermissionModel->isMember($id, $user)) {
            throw new AccessDeniedException();
        }
        return $id;
    }
}
