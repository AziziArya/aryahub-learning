<?php
declare(strict_types=1);

namespace AryaHub\Core;

final class Ids
{
    /** UUIDv7: 48-bit millisecond timestamp + random. Non-guessable and time-ordered (good for InnoDB index locality). */
    public static function uuidv7(): string
    {
        $ms = (int) floor(microtime(true) * 1000);
        $bytes = substr(pack('J', $ms), 2) . random_bytes(10);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x70);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $h = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20));
    }

    public static function isUuid(string $v): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
    }
}
