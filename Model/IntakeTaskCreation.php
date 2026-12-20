<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Packet\Job\IntakeTaskEventJob;
use RuntimeException;
use Throwable;

final class IntakeTaskCreation extends TaskCreationModel
{
    public function createForForm(array $form, string $description): int
    {
        return $this->create([
            'project_id' => $form['project_id'],
            'swimlane_id' => $form['swimlane_id'],
            'column_id' => $form['column_id'],
            'creator_id' => 0,
            'title' => $form['name'],
            'description' => $description,
        ]);
    }

    public function create(array $values): int
    {
        $owned = array_intersect_key($values, array_flip(['project_id', 'swimlane_id', 'column_id', 'title', 'description']));
        $this->prepare($values);
        $values = ['creator_id' => 0] + $owned + $values;
        $id = (int) $this->db->table(TaskModel::TABLE)->persist($values);
        if ($id < 1) {
            throw new RuntimeException('Unable to create the intake task.');
        }
        return $id;
    }

    public function notifyAfterCommit(int $id): void
    {
        try {
            $this->queueManager->push((new IntakeTaskEventJob($this->container))->withParams(
                $id,
                [TaskModel::EVENT_CREATE_UPDATE, TaskModel::EVENT_CREATE],
            ));
        } catch (Throwable) {
            $this->logger->error('Packet intake event dispatch failed.');
        }
        try {
            $this->hook->reference('model:task:creation:aftersave', $id);
        } catch (Throwable) {
            $this->logger->error('Packet intake after-save hook failed.');
        }
    }
}
