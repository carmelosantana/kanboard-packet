<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;

final class SubmissionFields
{
    public const BODY_BYTES = 16384;
    public const TRAP = '_intake_trap';
    private const MULTILINE_BYTES = 8192;
    private const SINGLE_LINE_BYTES = 255;

    public static function decode(string $body): array
    {
        if (strlen($body) > self::BODY_BYTES) {
            throw new InvalidArgumentException('Form body is too large.');
        }
        if ($body === '') {
            return [];
        }

        $pairs = explode('&', $body, FormDefinition::FIELD_LIMIT + 2);
        if (count($pairs) > FormDefinition::FIELD_LIMIT + 1 || preg_match('/%(?![0-9a-f]{2})/i', $body)) {
            throw new InvalidArgumentException('Malformed URL-encoded fields.');
        }

        $values = [];
        foreach ($pairs as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) !== 2) {
                throw new InvalidArgumentException('Malformed URL-encoded field.');
            }
            [$key, $value] = array_map(urldecode(...), $parts);
            if ($key !== self::TRAP && !FormDefinition::validFieldKey($key)
                || array_key_exists($key, $values)
                || preg_match('/[\x{00}-\x{08}\x{0b}\x{0c}\x{0e}-\x{1f}\x{7f}-\x{9f}]/u', $value) !== 0) {
                throw new InvalidArgumentException('Invalid or duplicate form field.');
            }
            $values[$key] = $value;
        }
        return $values;
    }

    public static function validate(array $fields, array $posted): array
    {
        $values = [];
        $errors = [];
        foreach ($fields as $key => $field) {
            $value = $posted[$key] ?? '';
            $multiline = $field['type'] === 'textarea';
            if (strlen($value) > ($multiline ? self::MULTILINE_BYTES : self::SINGLE_LINE_BYTES)) {
                $errors[$key] = 'too_long';
                continue;
            }
            if (!$multiline && preg_match('/[\r\n\t\p{Cc}\p{Zl}\p{Zp}]/u', $value)) {
                $errors[$key] = 'invalid';
                continue;
            }
            if (trim($value) === '') {
                if ($field['required']) {
                    $errors[$key] = 'required';
                }
                continue;
            }
            if ($field['type'] === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                $errors[$key] = 'invalid';
                continue;
            }
            $values[$key] = str_replace(["\r\n", "\r"], "\n", $value);
        }

        if (array_diff_key($posted, $fields, [self::TRAP => true]) !== []) {
            $errors['_form'] = 'unknown_field';
        }
        if ($errors === [] && $values === []) {
            $errors['_form'] = 'empty';
        }
        return ['values' => $values, 'errors' => $errors];
    }

    public static function description(array $fields, array $values): string
    {
        $blocks = [];
        foreach ($values as $key => $value) {
            $blocks[] = $fields[$key]['label'].":\n".$value;
        }
        return '    '.str_replace("\n", "\n    ", implode("\n\n", $blocks));
    }
}
