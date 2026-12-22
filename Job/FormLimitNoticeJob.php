<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Job;

use Kanboard\Job\BaseJob;
use Kanboard\Plugin\Packet\Model\NotificationFailed;
use Throwable;

final class FormLimitNoticeJob extends BaseJob
{
    public function withParams(string $formId, int $window): self
    {
        $this->jobParams = [$formId, $window];
        return $this;
    }

    public function execute(string $formId, int $window): void
    {
        try {
            ($this->container['packetLimitNotice'])($formId, $window);
        } catch (NotificationFailed $failure) {
            $this->logger->error('Packet limit notice failed for form '.$formId.': '.$failure->reason);
        } catch (Throwable) {
            $this->logger->error('Packet limit notice failed for form '.$formId);
        }
    }
}
