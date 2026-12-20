<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;
use JsonException;
use Kanboard\Core\Base;
use Throwable;

final class ResendService extends Base
{
    private const RECEIPTS = 'packet_resend_receipts';

    public function handle(string $authorization, string $contentType, string $peer, callable $readBody, ?string $key, ?int $now = null): array
    {
        try {
            if ($authorization === '') {
                return self::error(401, 'missing_api_key', 'Missing API key.');
            }
            $store = new FormStore($this->container);
            if (!preg_match('/\A(?i:Bearer) +(pkt_[a-f0-9]{64})\z/', $authorization, $match)
                || !($form = $store->authenticatedResend($match[1]))) {
                return self::error(401, 'validation_error', 'API key is invalid.');
            }
            $limiter = new RateLimiter($this->db->getConnection());
            $retry = $limiter->reserve($form['public_id'], $peer, $now);
            if ($retry) {
                return self::error(429, 'rate_limit_exceeded', 'Too many requests.') + ['retry' => $retry];
            }
            if (!preg_match('~\Aapplication/json(?:\s*;\s*charset\s*=\s*(?:"utf-8"|utf-8))?\s*\z~i', $contentType)) {
                return self::error(415, 'validation_error', 'Expected application/json.');
            }
            if ($key !== null && !preg_match('/\A[\x20-\x7e]{1,256}\z/', $key)) {
                return self::error(400, 'invalid_idempotency_key', 'Use 1 to 256 printable ASCII characters.');
            }
            $body = $readBody();
            if (!is_string($body)) {
                return self::unavailable();
            }
            if (strlen($body) > SubmissionFields::BODY_BYTES) {
                return self::error(413, 'validation_error', 'Message exceeds 16 KiB.');
            }
            try {
                $description = ResendMessage::description($body);
            } catch (JsonException) {
                return self::error(400, 'validation_error', 'Invalid JSON.');
            } catch (InvalidArgumentException $error) {
                return self::error(422, 'validation_error', $error->getMessage());
            }
            $receipt = $key === null ? null : [
                'form_id' => $form['public_id'],
                'key_hash' => hash('sha256', $key),
                'body_hash' => hash('sha256', $body),
            ];
            return $this->persist($store, $form, $match[1], $description, $receipt, $now ?? time());
        } catch (Throwable) {
            $this->logger->error('Packet Resend intake failed.');
            return self::unavailable();
        }
    }

    private function persist(FormStore $store, array $form, string $token, string $description, ?array $receipt, int $now): array
    {
        $creation = new IntakeTaskCreation($this->container);
        $taskId = 0;
        $result = $store->withProjectLock($form['project_id'], function (array $project) use ($store, $form, $token, $creation, $description, $receipt, $now, &$taskId): array {
            $live = $store->lockForm($form['public_id'], $token);
            if (!$live || !$live['enabled']) {
                return self::error(401, 'validation_error', 'API key is invalid.');
            }
            if ($live !== $form || !$store->lockedDestination($project, $form['project_id'], $form['swimlane_id'], $form['column_id'])) {
                return self::unavailable();
            }
            // The project lock serializes concurrent retries. Commit the receipt and task together.
            if ($receipt !== null) {
                $this->db->table(self::RECEIPTS)->eq('form_id', $form['public_id'])->lte('expires_at', $now)->remove();
                $old = $this->db->table(self::RECEIPTS)->eq('form_id', $form['public_id'])->eq('key_hash', $receipt['key_hash'])->findOne();
                if ($old) {
                    return $old['body_hash'] === $receipt['body_hash']
                        ? self::success($old['message_id'])
                        : self::error(409, 'invalid_idempotent_request', 'This key was used with a different payload.');
                }
            }
            $id = self::messageId();
            $taskId = $creation->createForForm($form, $description);
            if ($receipt !== null && !$this->db->table(self::RECEIPTS)->insert($receipt + ['message_id' => $id, 'expires_at' => $now + 86400])) {
                throw new \RuntimeException('Unable to save receipt.');
            }
            return self::success($id);
        });
        if ($taskId > 0) {
            $creation->notifyAfterCommit($taskId);
        }
        return $result;
    }

    private static function success(string $id): array
    {
        return ['status' => 200, 'body' => ['id' => $id]];
    }

    public static function error(int $status, string $name, string $message): array
    {
        return ['status' => $status, 'body' => ['statusCode' => $status, 'name' => $name, 'message' => $message]];
    }

    public static function unavailable(): array
    {
        return self::error(503, 'application_error', 'Intake temporarily unavailable.');
    }

    private static function messageId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
