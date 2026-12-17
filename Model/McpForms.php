<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/** McpServer has already authenticated a named token. These callbacks are not JSON-RPC methods. */
final class McpForms extends Base
{
    public function listForms(array $args): array
    {
        return (new FormStore($this->container))->summaries($this->project($args));
    }

    public function validateForm(array $args): array
    {
        $forms = (new FormStore($this->container))->list($this->project($args));
        $matches = array_values(array_filter($forms, static fn (array $form): bool => $form['name'] === $args['name']));
        if (count($matches) !== 1) {
            return ['valid' => false, 'errors' => ['_form' => $matches ? 'ambiguous_name' : 'not_found']];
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

    public function createDraft(array $args): array
    {
        $project = $this->adminProject($args);
        $store = new FormStore($this->container);
        $inbox = !isset($args['swimlane_id']) && !isset($args['column_id']);
        try {
            $id = $store->create($args, $inbox);
        } catch (InvalidArgumentException $error) {
            return ['created' => false, 'error' => $error->getMessage()];
        }
        return $this->inspectForm(['project_id' => $project, 'form_id' => $id]);
    }

    public function inspectForm(array $args): array
    {
        $project = $this->adminProject($args);
        $form = (new FormStore($this->container))->find($args['form_id']);
        if ($form === null || $form['project_id'] !== $project) {
            throw new AccessDeniedException();
        }
        return $form;
    }

    private function adminProject(array $args): int
    {
        if (!$this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
        return $this->project($args);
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
