<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Model\UserModel;

final class IntakeProcedure extends Base
{
    public function getFormIntakes(mixed $projectId): array
    {
        return (new FormStore($this->container))->summaries($this->authenticatedProject($projectId));
    }

    public function getPacketForms(mixed $projectId, int $limit = 50, int $offset = 0): array
    {
        return (new FormActions($this->container))->listFormDetails([
            'project_id' => $this->authenticatedProject($projectId), 'limit' => $limit, 'offset' => $offset,
        ]);
    }

    public function getPacketForm(mixed $projectId, string $formId): array
    {
        return (new FormActions($this->container))->inspectForm($this->formArgs($projectId, $formId));
    }

    public function validatePacketForm(mixed $projectId, string $name, string $body): array
    {
        return (new FormActions($this->container))->validateForm([
            'project_id' => $this->authenticatedProject($projectId), 'name' => $name, 'body' => $body,
        ]);
    }

    public function createResendIntake(mixed $projectId, string $name, ?int $swimlaneId = null, ?int $columnId = null): array
    {
        return (new FormActions($this->container))->createResend([
            'project_id' => $this->authenticatedProject($projectId), 'name' => $name,
            'swimlane_id' => $swimlaneId, 'column_id' => $columnId,
        ]);
    }

    public function rotateResendIntakeToken(mixed $projectId, string $formId): array
    {
        return (new FormActions($this->container))->rotateResend($this->formArgs($projectId, $formId));
    }

    public function disablePacketForm(mixed $projectId, string $formId): array
    {
        return (new FormActions($this->container))->disableForm($this->formArgs($projectId, $formId));
    }

    private function formArgs(mixed $projectId, string $formId): array
    {
        return ['project_id' => $this->authenticatedProject($projectId), 'form_id' => $formId];
    }

    private function authenticatedProject(mixed $projectId): int
    {
        $id = is_int($projectId) || is_string($projectId)
            ? filter_var($projectId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]])
            : false;
        $userId = (int) $this->userSession->getId();
        $username = $this->api->getUsername();
        if ($id === false || $userId < 1 || $username === '' || $username === 'jsonrpc'
            || $username !== $this->userSession->getUsername() || !$this->projectPermissionModel->isMember($id, $userId)) {
            throw new AccessDeniedException();
        }
        $token = $this->db->table(UserModel::TABLE)->eq('id', $userId)->eq('is_active', 1)->findOneColumn('api_access_token');
        $password = $this->api->getPassword();
        if (!is_string($token) || $token === '' || !is_string($password) || !hash_equals($token, $password)) {
            throw new AccessDeniedException();
        }
        return $id;
    }
}
