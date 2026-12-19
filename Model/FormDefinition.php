<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use InvalidArgumentException;

final class FormDefinition
{
    public const FIELD_LIMIT = 16;
    private const LABEL_BYTES = 100;
    private const DEFINITION_BYTES = 4096;

    public static function origin(string $origin): ?string
    {
        $pattern = '~\A(https?)://(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?\z~i';
        if (strlen($origin) > 270 || preg_match($pattern, $origin, $parts) !== 1) {
            return null;
        }
        $scheme = strtolower($parts[1]);
        $host = strtolower($parts[2]);
        $port = isset($parts[3]) ? (int) $parts[3] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            return null;
        }

        if ($host[0] === '[') {
            $packed = inet_pton(substr($host, 1, -1));
            if ($packed === false || strlen($packed) !== 16) {
                return null;
            }
            $host = '['.inet_ntop($packed).']';
            $loopback = $host === '[::1]';
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $loopback = str_starts_with($host, '127.');
        } else {
            $lastLabel = substr(strrchr('.'.$host, '.'), 1);
            if (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                || !preg_match('/[a-z]/', $lastLabel)
                || preg_match('/\A0x[0-9a-f]+\z/', $lastLabel)) {
                return null;
            }
            $loopback = false;
        }

        if ($scheme === 'http' && !$loopback) {
            return null;
        }
        $portSuffix = $port === ($scheme === 'https' ? 443 : 80) ? '' : ':'.$port;
        return $scheme.'://'.$host.$portSuffix;
    }

    public static function name(string $value): ?string
    {
        if (strlen($value) > self::LABEL_BYTES || preg_match('/\A[^\p{Cc}\p{Cf}\p{Zl}\p{Zp}]*\z/u', $value) !== 1) {
            return null;
        }
        $name = trim($value, ' ');
        return $name === '' ? null : $name;
    }

    public static function fields(string $lines): array
    {
        if (strlen($lines) > self::DEFINITION_BYTES) {
            throw new InvalidArgumentException('Field definitions are too long.');
        }

        $fields = [];
        foreach (preg_split('/\r\n|\n/', $lines) as $line) {
            if (trim($line, ' ') === '') {
                continue;
            }
            $parts = array_map(static fn (string $part): string => trim($part, ' '), explode('|', $line));
            if (count($parts) !== 4) {
                throw new InvalidArgumentException('Each field needs an identifier, label, type, and requirement.');
            }
            [$key, $label, $type, $requirement] = $parts;
            if (!self::validFieldKey($key) || isset($fields[$key]) || self::name($label) === null
                || !in_array($type, ['text', 'email', 'textarea'], true)
                || !in_array($requirement, ['required', 'optional'], true)) {
                throw new InvalidArgumentException('Use unique field identifiers, valid labels, and the supported types and requirements.');
            }

            $fields[$key] = ['label' => $label, 'type' => $type, 'required' => $requirement === 'required'];
        }
        if (count($fields) < 1 || count($fields) > self::FIELD_LIMIT
            || strlen(json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > self::DEFINITION_BYTES) {
            throw new InvalidArgumentException('Provide one to sixteen fields within the configuration size limit.');
        }
        return $fields;
    }

    /** The line format that fields() reads. */
    public static function lines(array $fields): string
    {
        $lines = [];
        foreach ($fields as $key => $field) {
            $lines[] = implode(' | ', [$key, $field['label'], $field['type'], $field['required'] ? 'required' : 'optional']);
        }
        return implode("\n", $lines);
    }

    public static function validFieldKey(string $key): bool
    {
        return preg_match('/\A[a-z][a-z0-9_-]{0,39}\z/', $key) === 1;
    }
}
