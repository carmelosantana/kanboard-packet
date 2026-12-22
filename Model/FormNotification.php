<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use Closure;
use RuntimeException;

final class FormNotification
{
    public const RESPONSE_BYTES = 65536;

    public function __construct(private readonly ?Closure $transport = null) {}

    public function send(array $config, string $formId, int $taskId): void
    {
        $site = $config[$formId] ?? null;
        if ($site === null) {
            return;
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
        if (!filter_var($site['to'], FILTER_VALIDATE_EMAIL) || !FormStore::validId($formId) || $taskId < 1) {
            throw new RuntimeException('Invalid notification destination.');
        }
        $link = rtrim($site['board'], '/').'/?controller=TaskViewController&action=show&task_id='.$taskId;
        $send = $this->transport ?? self::post(...);
        $send($site['endpoint'], $site['key'], "packet-$formId-$taskId", [
            'from' => $site['from'],
            'to' => [$site['to']],
            'subject' => "New form submission (#$taskId)",
            'text' => "View the submission in Kanboard:\n$link",
        ]);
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

    private static function post(string $url, string $key, string $id, array $message): void
    {
        $result = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 13,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer '.$key,
                'Content-Type: application/json',
                'Idempotency-Key: '.$id,
            ],
            CURLOPT_POSTFIELDS => json_encode($message, JSON_THROW_ON_ERROR),
            CURLOPT_WRITEFUNCTION => self::collector($result, self::RESPONSE_BYTES),
        ]);
        if (curl_exec($ch) !== true || intdiv(curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 100) !== 2
            || empty(json_decode($result, true, flags: JSON_THROW_ON_ERROR)['id'])) {
            throw new RuntimeException('Notification rejected.');
        }
    }
}
