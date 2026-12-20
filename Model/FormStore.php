<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use PDO;
use RuntimeException;
use Throwable;

final class FormStore extends Base
{
    public const TABLE = 'packet_forms';

    public static function isResend(array $form): bool
    {
        return ($form['type'] ?? null) === 'resend';
    }

    public function find(string $id): ?array
    {
        if (!self::validId($id)) {
            return null;
        }
        return $this->hydrate($this->db->table(self::TABLE)->eq('public_id', $id)->findOne() ?? []);
    }

    public static function validId(string $id): bool
    {
        return preg_match('/\A[0-9a-f]{32}\z/', $id) === 1;
    }

    public function list(?int $projectId = null, ?int $limit = null, int $offset = 0): array
    {
        $query = $this->db->table(self::TABLE)->asc('name')->asc('public_id');
        if ($projectId !== null) {
            $query->eq('project_id', $projectId);
        }
        if ($limit !== null) {
            $query->limit($limit)->offset($offset);
        }
        return array_map($this->hydrate(...), $query->findAll());
    }

    public function summaries(int $id, ?int $limit = null, int $offset = 0): array
    {
        return array_map(static fn (array $form): array => [
            'name' => $form['name'],
            'enabled' => $form['enabled'],
        ], $this->list($id, $limit, $offset));
    }

    public function destination(int $projectId, int $swimlaneId, int $columnId): bool
    {
        if (min($projectId, $swimlaneId, $columnId) < 1) {
            return false;
        }
        return $this->matchesDestination(
            $this->projectModel->getById($projectId) ?? [],
            $this->swimlaneModel->getById($swimlaneId) ?? [],
            $this->columnModel->getById($columnId) ?? [],
            $projectId,
        );
    }

    public function create(array $input, bool $createInbox): string
    {
        return $this->insertForm($input, $createInbox, $this->definition($input));
    }

    public function createResend(array $input, bool $createInbox): array
    {
        $token = 'pkt_'.bin2hex(random_bytes(32));
        $id = $this->insertForm($input, $createInbox, [
            'name' => $this->name($input),
            'origin' => '',
            'field_definitions' => '{}',
            'resend_token_hash' => hash('sha256', $token),
            'enabled' => 0,
        ]);
        return ['form_id' => $id, 'token' => $token];
    }

    public function authenticatedResend(string $token): ?array
    {
        $row = $this->db->table(self::TABLE)->eq('resend_token_hash', hash('sha256', $token))->eq('enabled', 1)->findOne();
        return $this->hydrate($row ?? []);
    }

    public function rotateResend(string $id): string
    {
        $token = 'pkt_'.bin2hex(random_bytes(32));
        $statement = $this->db->getConnection()->prepare(
            'UPDATE packet_forms SET resend_token_hash = ? WHERE public_id = ? AND resend_token_hash IS NOT NULL',
        );
        $statement->execute([hash('sha256', $token), $id]);
        if ($statement->rowCount() !== 1) {
            throw new InvalidArgumentException('Select a Resend form.');
        }
        return $token;
    }

    private function insertForm(array $input, bool $createInbox, array $definition): string
    {
        $projectId = $this->coordinate($input, 'project_id');
        $id = bin2hex(random_bytes(16));

        return $this->withProjectLock($projectId, function (array $project) use ($input, $definition, $id, $projectId, $createInbox): string {
            if (!$this->availableProject($project)) {
                throw new InvalidArgumentException('Select an active project with public sharing disabled.');
            }
            if ($createInbox) {
                [$swimlaneId, $columnId] = $this->setupInbox($projectId);
            } else {
                $swimlaneId = $this->coordinate($input, 'swimlane_id');
                $columnId = $this->coordinate($input, 'column_id');
            }
            if (!$this->lockedDestination($project, $projectId, $swimlaneId, $columnId)) {
                throw new InvalidArgumentException('Select an active swimlane and a column from the selected project.');
            }
            $row = $definition + [
                'public_id' => $id,
                'project_id' => $projectId,
                'swimlane_id' => $swimlaneId,
                'column_id' => $columnId,
                'enabled' => 0,
            ];
            if (!$this->db->table(self::TABLE)->insert($row)) {
                throw new RuntimeException('Unable to save the form.');
            }
            return $id;
        });
    }

    /** Updates form configuration without changing activation state. */
    public function update(string $id, array $input): bool
    {
        unset($input['enabled']);
        return $this->change($id, static fn (array $form): array => $input);
    }

    public function enable(string $id): bool
    {
        return $this->change($id, static fn (): array => ['enabled' => true], true);
    }

    public function disable(string $id): bool
    {
        return $this->change($id, static fn (): array => ['enabled' => false], true);
    }

    /** Changes the settings that are sent, and only while the form is off. It can never turn a form on. */
    public function updateDraft(string $id, array $input): bool
    {
        $input = array_intersect_key($input, array_flip(['name', 'origin', 'fields', 'swimlane_id', 'column_id']));
        if ($input === []) {
            throw new InvalidArgumentException('Send at least one setting to change.');
        }
        return $this->change($id, static function (array $form) use ($input): array {
            if ($form['enabled']) {
                throw new InvalidArgumentException('This form is turned on. Disable it before editing the draft.');
            }
            if (self::isResend($form)) {
                if (array_key_exists('origin', $input) || array_key_exists('fields', $input)) {
                    throw new InvalidArgumentException('Resend uses a fixed email format without a website origin.');
                }
                return $input;
            }
            return $input + ['name' => $form['name'], 'origin' => $form['origin'], 'fields' => FormDefinition::lines($form['fields'])];
        });
    }

    /** @param callable(array): array $edit gets the locked form and returns the settings to change */
    private function change(string $id, callable $edit, bool $allowEnabled = false): bool
    {
        $existing = $this->find($id);
        if ($existing === null) {
            return false;
        }
        $projectId = $existing['project_id'];
        return $this->withProjectLock($projectId, function (array $project) use ($id, $edit, $projectId, $allowEnabled): bool {
            $form = $this->lockForm($id);
            if ($form === null || $form['project_id'] !== $projectId) {
                return false;
            }
            $input = $edit($form);
            if (array_key_exists('project_id', $input) && $this->coordinate($input, 'project_id') !== $projectId) {
                throw new InvalidArgumentException('Create a separate form to change its project.');
            }

            $changes = [];
            if (self::isResend($form)) {
                if (array_key_exists('name', $input)) {
                    $changes['name'] = $this->name($input);
                }
            } elseif (isset($input['name'], $input['origin'], $input['fields'])) {
                $changes = $this->definition($input);
            }
            foreach (['swimlane_id', 'column_id'] as $key) {
                if (array_key_exists($key, $input)) {
                    $changes[$key] = $this->coordinate($input, $key);
                }
            }
            if ($allowEnabled && array_key_exists('enabled', $input)) {
                $changes['enabled'] = $input['enabled'] === true ? 1 : 0;
            }
            $next = $changes + $form;
            if (($next['enabled'] || $next['swimlane_id'] !== $form['swimlane_id'] || $next['column_id'] !== $form['column_id'])
                && !$this->lockedDestination($project, $projectId, $next['swimlane_id'], $next['column_id'])) {
                throw new InvalidArgumentException('Select an active swimlane and a column in an active, unshared project.');
            }

            return $changes === [] || $this->db->table(self::TABLE)->eq('public_id', $id)->update($changes);
        });
    }

    public function withProjectLock(int $projectId, callable $work): mixed
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                // Make the first statement a write so no SQLite read snapshot precedes the lock.
                $pdo->prepare('UPDATE projects SET id = id WHERE id = ?')->execute([$projectId]);
            }
            $result = $work($this->lockRow('projects', 'id', $projectId));
            $pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public function lockForm(string $id, ?string $resendToken = null): ?array
    {
        $row = $this->lockRow(self::TABLE, 'public_id', $id);
        if ($resendToken !== null && !hash_equals($row['resend_token_hash'] ?? '', hash('sha256', $resendToken))) {
            return null;
        }
        return $this->hydrate($row);
    }

    public function lockedDestination(array $project, int $projectId, int $swimlaneId, int $columnId): bool
    {
        if (min($projectId, $swimlaneId, $columnId) < 1 || !$this->availableProject($project)) {
            return false;
        }
        return $this->matchesDestination(
            $project,
            $this->lockRow('swimlanes', 'id', $swimlaneId),
            $this->lockRow('columns', 'id', $columnId),
            $projectId,
        );
    }

    private function lockRow(string $table, string $key, int|string $id): array
    {
        $pdo = $this->db->getConnection();
        $suffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $statement = $pdo->prepare("SELECT * FROM $table WHERE $key = ?".$suffix);
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function matchesDestination(array $project, array $lane, array $column, int $projectId): bool
    {
        return $this->availableProject($project)
            && (int) ($project['id'] ?? 0) === $projectId
            && (bool) ($lane['is_active'] ?? false)
            && (int) ($lane['project_id'] ?? 0) === $projectId
            && (int) ($column['project_id'] ?? 0) === $projectId;
    }

    private function availableProject(array $project): bool
    {
        return (bool) ($project['is_active'] ?? false) && !(bool) ($project['is_public'] ?? false);
    }

    private function setupInbox(int $projectId): array
    {
        $lanes = array_values(array_filter($this->swimlaneModel->getAll($projectId), static fn (array $lane): bool => strcasecmp($lane['name'], 'Inbox') === 0));
        $columns = array_values(array_filter($this->columnModel->getAll($projectId), static fn (array $column): bool => strcasecmp($column['title'], 'Inbox') === 0));
        if (count($lanes) > 1 || count($columns) > 1
            || ($lanes !== [] && ($lanes[0]['name'] !== 'Inbox' || !(bool) $lanes[0]['is_active']))
            || ($columns !== [] && $columns[0]['title'] !== 'Inbox')) {
            throw new InvalidArgumentException('Inbox is ambiguous or inactive. Select a destination explicitly.');
        }

        $swimlaneId = (int) ($lanes[0]['id'] ?? $this->swimlaneModel->create($projectId, 'Inbox'));
        $columnId = (int) ($columns[0]['id'] ?? $this->columnModel->create($projectId, 'Inbox'));
        if (min($swimlaneId, $columnId) < 1) {
            throw new RuntimeException('Unable to create the Inbox.');
        }
        return [$swimlaneId, $columnId];
    }

    private function name(array $input): string
    {
        return FormDefinition::name(is_string($input['name'] ?? null) ? $input['name'] : '')
            ?? throw new InvalidArgumentException('Enter a valid form name.');
    }

    private function definition(array $input): array
    {
        $name = FormDefinition::name(is_string($input['name'] ?? null) ? $input['name'] : '');
        $origin = FormDefinition::origin(is_string($input['origin'] ?? null) ? trim($input['origin'], ' ') : '');
        if ($name === null || $origin === null) {
            throw new InvalidArgumentException('Enter a form name and one valid website origin.');
        }
        $fields = FormDefinition::fields(is_string($input['fields'] ?? null) ? $input['fields'] : '');
        return [
            'name' => $name,
            'origin' => $origin,
            'field_definitions' => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    private function coordinate(array $input, string $key): int
    {
        $value = $input[$key] ?? null;
        if ((!is_string($value) && !is_int($value)) || ($id = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 2147483647],
        ])) === false) {
            throw new InvalidArgumentException('Choose a valid project, swimlane, and column.');
        }
        return $id;
    }

    private function hydrate(array $row): ?array
    {
        if ($row === []) {
            return null;
        }
        foreach (['project_id', 'swimlane_id', 'column_id'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['enabled'] = (bool) $row['enabled'];
        $row['fields'] = json_decode($row['field_definitions'], true, flags: JSON_THROW_ON_ERROR);
        if (isset($row['resend_token_hash'])) {
            $row['type'] = 'resend';
        }
        unset($row['field_definitions'], $row['resend_token_hash']);
        return $row;
    }
}
