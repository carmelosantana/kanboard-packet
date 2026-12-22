<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use Closure;
use RuntimeException;

final class FormNotification
{
    public const RESPONSE_BYTES = 65536;
    public const TIMEOUT_SECONDS = 5;
    private const TLS_ERRORS = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    public function __construct(private readonly ?Closure $transport = null) {}

    public function send(array $config, string $formId, int $taskId, string $eventId): void
    {
        $site = self::site($config, $formId);
        if ($site === null) {
            return;
        }
        if ($taskId < 1 || preg_match('/\A[0-9a-f]{32}\z/', $eventId) !== 1) {
            throw new RuntimeException('Invalid notification destination.');
        }
        $link = rtrim($site['board'], '/').'/?controller=TaskViewController&action=show&task_id='.$taskId;
        $send = $this->transport ?? self::post(...);
        $send($site['endpoint'], $site['key'], "packet-$formId-$taskId-$eventId", [
            'from' => $site['from'],
            'to' => [$site['to']],
            'subject' => "New form submission (#$taskId)",
            'text' => "View the submission in Kanboard:\n$link",
        ]);
    }

    /** Tells the form's recipient once per hourly window that later submissions in it send no mail. */
    public function sendLimitNotice(array $config, string $formId, int $window): void
    {
        $site = self::site($config, $formId);
        if ($site === null) {
            return;
        }
        if ($window < 1) {
            throw new RuntimeException('Invalid notification window.');
        }
        $send = $this->transport ?? self::post(...);
        $send($site['endpoint'], $site['key'], "packet-$formId-limit-$window", [
            'from' => $site['from'],
            'to' => [$site['to']],
            'subject' => 'Form notification limit reached for this hour',
            'text' => "Packet has sent as many notifications this hour as it allows. Submissions still create tasks"
                ." in Kanboard, and notifications resume next hour.\n".rtrim($site['board'], '/').'/',
        ]);
    }

    /** The validated route for $formId, or null when the form is not configured. */
    private static function site(array $config, string $formId): ?array
    {
        $site = $config[$formId] ?? null;
        if ($site === null) {
            return null;
        }
        foreach (['endpoint', 'board', 'from', 'to', 'key'] as $field) {
            if (!is_string($site[$field] ?? null) || $site[$field] === '' || preg_match('/[\x00-\x1f\x7f]/', $site[$field])) {
                throw new RuntimeException('Invalid notification configuration.');
            }
        }
        foreach ([$site['endpoint'], $site['board']] as $url) {
            if (!filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https'
                || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_QUERY) !== null
                || parse_url($url, PHP_URL_FRAGMENT) !== null) {
                throw new RuntimeException('Expected an HTTPS URL.');
            }
        }
        if (!filter_var($site['to'], FILTER_VALIDATE_EMAIL) || !FormStore::validId($formId)) {
            throw new RuntimeException('Invalid notification destination.');
        }
        if (!self::validSender($site['from'])) {
            throw new RuntimeException('Invalid notification sender.');
        }
        return $site;
    }

    /** An address, `Name <address>` or `"Name, with commas" <address>`. */
    public static function validSender(string $from): bool
    {
        if (filter_var($from, FILTER_VALIDATE_EMAIL) !== false) {
            return true;
        }
        return preg_match('/\A(?:"[^"\\\\]*"|[^"<>,;@\\\\]*?)\s*<([^<>\s]+)>\z/', $from, $match) === 1
            && filter_var($match[1], FILTER_VALIDATE_EMAIL) !== false;
    }

    /** A cURL write callback that keeps at most $max bytes and aborts the transfer past it. */
    public static function collector(string &$buffer, int $max): Closure
    {
        $over = false;
        return static function ($ch, string $chunk) use (&$buffer, $max, &$over): int {
            if ($over || strlen($buffer) + strlen($chunk) > $max) {
                $over = true;
                return 0;
            }
            $buffer .= $chunk;
            return strlen($chunk);
        };
    }

    /** Posts one message; $options exist for tests (a private CA, a fixed resolve). */
    public static function post(string $url, string $key, string $id, array $message, array $options = []): void
    {
        $result = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$key,
                'Content-Type: application/json',
                'Idempotency-Key: '.$id,
            ],
            CURLOPT_POSTFIELDS => json_encode($message, JSON_THROW_ON_ERROR),
            CURLOPT_WRITEFUNCTION => self::collector($result, self::RESPONSE_BYTES),
        ] + $options);
        if (curl_exec($ch) !== true) {
            $errno = curl_errno($ch);
            throw new NotificationFailed(match (true) {
                $errno === CURLE_WRITE_ERROR => NotificationFailed::OVERSIZED,
                $errno === CURLE_OPERATION_TIMEDOUT => NotificationFailed::TIMEOUT,
                in_array($errno, self::TLS_ERRORS, true) => NotificationFailed::TLS,
                default => NotificationFailed::CONNECTION,
            });
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (intdiv($status, 100) !== 2) {
            throw new NotificationFailed('HTTP '.$status);
        }
        $reply = json_decode($result, true);
        if (!is_array($reply) || !is_string($reply['id'] ?? null) || $reply['id'] === '') {
            throw new NotificationFailed(NotificationFailed::INVALID_REPLY);
        }
    }
}
