<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;
use Kanboard\Core\Base;
use Kanboard\Plugin\Packet\Job\FormLimitNoticeJob;
use Kanboard\Plugin\Packet\Job\FormNotificationJob;
use Throwable;

final class SubmissionService extends Base
{
    public const MESSAGES = [
        202 => 'Your submission was received.',
        400 => 'The form could not be read.',
        403 => 'Submit this form from its configured website.',
        404 => 'This form is unavailable.',
        405 => 'Submit this form using POST.',
        413 => 'The submission is too large.',
        415 => 'This form requires URL-encoded UTF-8 fields.',
        422 => 'Check the form fields and submit again.',
        429 => 'Too many requests. Wait and try again.',
        503 => 'The form is temporarily unavailable.',
    ];

    private int $taskId = 0;

    /** The task made by the last call of handle(), or 0. For plugins that hand in a form themselves; no answer to a website holds it. */
    public function taskId(): int
    {
        return $this->taskId;
    }

    public function handle(string $id, string $origin, string $contentType, string $peer, callable $readBody, ?int $now = null): array
    {
        $allowed = null;
        $this->taskId = 0;
        try {
            $store = new FormStore($this->container);
            $form = $store->find($id);
            if ($form === null || FormStore::isResend($form) || !$form['enabled']) {
                return self::result(404);
            }
            if ($origin !== $form['origin'] || FormDefinition::origin($origin) !== $origin) {
                return self::result(403);
            }
            $allowed = $origin;
            $limiter = new RateLimiter($this->db->getConnection());
            $retry = $limiter->reserve($id, $peer, $now);
            if ($retry !== 0) {
                return self::result(429, $allowed) + ['retry' => $retry];
            }
            if (preg_match('~\Aapplication/x-www-form-urlencoded(?:\s*;\s*charset\s*=\s*(?:"utf-8"|utf-8))?\s*\z~i', $contentType) !== 1) {
                return self::result(415, $allowed);
            }

            $body = $readBody();
            if (!is_string($body)) {
                return self::result(503, $allowed);
            }
            if (strlen($body) > SubmissionFields::BODY_BYTES) {
                return self::result(413, $allowed);
            }
            try {
                $posted = SubmissionFields::decode($body);
            } catch (InvalidArgumentException) {
                return self::result(400, $allowed);
            }
            if (($posted[SubmissionFields::TRAP] ?? '') !== '') {
                return self::result(202, $allowed);
            }
            $validation = SubmissionFields::validate($form['fields'], $posted);
            if ($validation['errors'] !== []) {
                return self::result(422, $allowed) + ['fields' => $validation['errors']];
            }

            return $this->persist($store, $form, $validation['values'], $now);
        } catch (Throwable) {
            $this->logger->error('Packet intake processing failed.');
            return self::result(503, $allowed);
        }
    }

    private function persist(FormStore $store, array $form, array $values, ?int $now): array
    {
        $creation = new IntakeTaskCreation($this->container);
        $taskId = 0;
        $result = $store->withProjectLock($form['project_id'], function (array $project) use ($store, $form, $values, $creation, &$taskId): array {
            $live = $store->lockForm($form['public_id']);
            if ($live === null || !$live['enabled']) {
                return self::result(404);
            }
            if ($live['origin'] !== $form['origin']) {
                return self::result(403);
            }
            if ($live !== $form || !$store->lockedDestination($project, $form['project_id'], $form['swimlane_id'], $form['column_id'])) {
                return self::result(503, $form['origin']);
            }

            $taskId = $creation->createForForm($form, SubmissionFields::description($form['fields'], $values));
            return self::result(202, $form['origin']);
        });
        if ($taskId > 0) {
            $this->taskId = $taskId;
            $creation->notifyAfterCommit($taskId);
            if ($this->notifies($form['public_id'])) {
                try {
                    $limiter = new RateLimiter($this->db->getConnection());
                    if (!$limiter->reserveNotification($form['public_id'], $now)) {
                        $this->logger->error('Packet notification cap reached for task '.$taskId);
                        $window = $limiter->limitNotice($form['public_id'], $now);
                        if ($window !== null && isset($this->container['packetLimitNotice'])) {
                            if ($limiter->reserveLimitNotice($window)) {
                                $this->queueManager->push((new FormLimitNoticeJob($this->container))->withParams($form['public_id'], $window));
                            } else {
                                $this->logger->error('Packet limit notice cap reached for form '.$form['public_id']);
                            }
                        }
                        return $result;
                    }
                    $this->queueManager->push((new FormNotificationJob($this->container))->withParams($form['public_id'], $taskId));
                } catch (Throwable) {
                    $this->logger->error('Packet notification queue failed for task '.$taskId);
                }
            }
        }
        return $result;
    }

    /** Only forms listed in PACKET_MAIL_CONFIG use a notification slot or queue a job. */
    private function notifies(string $formId): bool
    {
        try {
            return isset($this->container['packetNotify'], $this->container['packetMailConfig'])
                && is_array($this->container['packetMailConfig'][$formId] ?? null);
        } catch (Throwable) {
            return false;
        }
    }

    public static function result(int $status, ?string $origin = null): array
    {
        return ['status' => $status, 'message' => self::MESSAGES[$status], 'origin' => $origin];
    }
}
