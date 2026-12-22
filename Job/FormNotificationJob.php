<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Job;

use Kanboard\Job\BaseJob;
use Kanboard\Plugin\Packet\Model\NotificationFailed;
use Throwable;

final class FormNotificationJob extends BaseJob
{
    /** Gives the job its own event ID; the queue stores it with the job, so replays keep it. */
    public function withParams(string $formId, int $taskId): self
    {
        $this->jobParams = [$formId, $taskId, bin2hex(random_bytes(16))];
        return $this;
    }

    public function execute(string $formId, int $taskId, string $eventId): void
    {
        try {
            ($this->container['packetNotify'])($formId, $taskId, $eventId);
        } catch (NotificationFailed $failure) {
            $this->logger->error('Packet notification failed for task '.$taskId.': '.$failure->reason);
        } catch (Throwable) {
            $this->logger->error('Packet notification failed for task '.$taskId);
        }
    }
}
