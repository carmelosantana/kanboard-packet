<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Job;

use Kanboard\Job\BaseJob;
use Throwable;

final class FormNotificationJob extends BaseJob
{
    public function withParams(string $formId, int $taskId): self
    {
        $this->jobParams = [$formId, $taskId];
        return $this;
    }

    public function execute(string $formId, int $taskId): void
    {
        try {
            ($this->container['packetNotify'])($formId, $taskId);
        } catch (Throwable) {
            $this->logger->error('Packet notification failed for task '.$taskId);
        }
    }
}
