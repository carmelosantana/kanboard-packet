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
        return array_map(static fn (array $form): array => [
            'name' => $form['name'],
            'enabled' => $form['enabled'],
        ], (new FormStore($this->container))->list($id));
    }
}
