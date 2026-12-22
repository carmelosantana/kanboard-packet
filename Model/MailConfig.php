<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use Psr\Log\LoggerInterface;

/** Reads the PACKET_MAIL_CONFIG file; a file that cannot be used turns notifications off with one log line. */
final class MailConfig
{
    public static function load(string $path, LoggerInterface $logger): array
    {
        $json = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        if ($json === false) {
            $logger->error('Packet notifications are off: PACKET_MAIL_CONFIG is missing or unreadable.');
            return [];
        }
        $config = json_decode($json, true);
        if (!is_array($config) || array_is_list($config) && $config !== []) {
            $logger->error('Packet notifications are off: PACKET_MAIL_CONFIG is not a JSON object of forms.');
            return [];
        }
        return array_filter($config, 'is_array');
    }
}
