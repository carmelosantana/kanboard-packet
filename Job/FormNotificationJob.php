<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Job;

use Kanboard\Job\BaseJob;
use Kanboard\Plugin\Packet\Model\NotificationFailed;
use Throwable;

final class FormNotificationJob extends BaseJob
{
    public function withParams(string $formId, int $taskId, int $createdAt): self
    {
        $this->jobParams = [$formId, $taskId, $createdAt];
        return $this;
    }

    public function execute(string $formId, int $taskId, int $createdAt): void
    {
        try {
            ($this->container['packetNotify'])($formId, $taskId, $createdAt);
        } catch (NotificationFailed $failure) {
            $this->logger->error('Packet notification failed for task '.$taskId.': '.$failure->reason);
        } catch (Throwable) {
            $this->logger->error('Packet notification failed for task '.$taskId);
        }
    }
}
