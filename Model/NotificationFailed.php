<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Model;

use RuntimeException;

/** A delivery failure whose reason is safe to log: it never holds the reply body or the key. */
final class NotificationFailed extends RuntimeException
{
    public const OVERSIZED = 'reply over 64 KiB';
    public const TIMEOUT = 'timed out';
    public const TLS = 'TLS failure';
    public const CONNECTION = 'connection failed';
    public const INVALID_REPLY = 'reply without a message id';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
