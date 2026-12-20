<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;

final class ResendMessage
{
    private const LABELS = [
        'from' => 'From', 'to' => 'To', 'cc' => 'Cc', 'reply_to' => 'Reply to',
        'subject' => 'Subject', 'tags' => 'Tags', 'message' => 'Message',
    ];

    public static function validate(string $body): array
    {
        try {
            self::description($body);
            return ['valid' => true, 'errors' => []];
        } catch (\JsonException | InvalidArgumentException) {
            return ['valid' => false, 'errors' => ['_form' => 'invalid_email_payload']];
        }
    }

    public static function description(string $body): string
    {
        if (strlen($body) > SubmissionFields::BODY_BYTES) {
            throw new InvalidArgumentException('Message exceeds 16 KiB.');
        }
        $message = json_decode($body, false, 16, JSON_THROW_ON_ERROR);
        if (!is_object($message) || array_diff(array_keys((array) $message), [
            'from', 'to', 'cc', 'bcc', 'reply_to', 'subject', 'text', 'html', 'tags', 'headers',
        ])) {
            throw new InvalidArgumentException('Expected one inline email without attachments, templates, scheduling or extra fields.');
        }
        if (!is_string($message->from ?? null) || !isset($message->to) || !self::line($message->subject ?? null)) {
            throw new InvalidArgumentException('Provide from, to and subject.');
        }

        $values = [];
        foreach (['from', 'to', 'cc', 'bcc', 'reply_to'] as $field) {
            if (!isset($message->$field)) {
                continue;
            }
            $addresses = is_string($message->$field) ? [$message->$field] : $message->$field;
            if (!is_array($addresses) || count($addresses) > 50 || ($field === 'to' && !$addresses)) {
                throw new InvalidArgumentException('Invalid address list.');
            }
            foreach ($addresses as $address) {
                if (!self::line($address) || !filter_var(preg_replace('/\A[^<>]*<([^<>]+)>\z/', '$1', $address), FILTER_VALIDATE_EMAIL)) {
                    throw new InvalidArgumentException('Invalid email address.');
                }
            }
            // Blind recipients and custom headers never enter a shared task.
            if ($field !== 'bcc' && $addresses) {
                $values[$field] = implode(', ', $addresses);
            }
        }
        $values['subject'] = $message->subject;
        if (isset($message->headers) && !is_object($message->headers)) {
            throw new InvalidArgumentException('Expected a headers object.');
        }
        if (isset($message->tags)) {
            if (!is_array($message->tags)) {
                throw new InvalidArgumentException('Expected a tags array.');
            }
            $tags = [];
            foreach ($message->tags as $tag) {
                if (!self::line($tag->name ?? null) || !self::line($tag->value ?? null)) {
                    throw new InvalidArgumentException('Invalid tag.');
                }
                $tags[] = $tag->name.'='.$tag->value;
            }
            if ($tags) {
                $values['tags'] = implode(', ', $tags);
            }
        }

        $text = $message->text ?? '';
        $html = $message->html ?? '';
        if (!is_string($text) || !is_string($html)) {
            throw new InvalidArgumentException('Expected text or html as a string.');
        }
        if (trim($text) === '') {
            $html = preg_replace('~<(head|script|style)\b[^>]*>.*?</\1\s*>~is', '', $html);
            $html = preg_replace('~<(?:br\b[^>]*|/(?:p|div|li|tr|h[1-6]))>~i', "\n", $html);
            $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (trim($text) === '' || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)) {
            throw new InvalidArgumentException('Provide a nonempty text or html message.');
        }
        $values['message'] = str_replace(["\r\n", "\r"], "\n", trim($text));
        return SubmissionFields::description(array_map(static fn ($label) => ['label' => $label], self::LABELS), $values);
    }

    private static function line(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && !preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value);
    }
}
