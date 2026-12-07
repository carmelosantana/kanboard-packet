<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Job;

use Kanboard\Event\TaskEvent;
use Kanboard\Job\TaskEventJob;

final class IntakeTaskEventJob extends TaskEventJob
{
    protected function fireEvent($eventName, TaskEvent $event): void
    {
        $this->dispatcher->dispatch($event, $eventName);
    }
}
