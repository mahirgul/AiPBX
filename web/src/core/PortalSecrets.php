<?php

declare(strict_types=1);

/**
 * L0 kernel secret accessors shared by internal loopback dispatch and mobile
 * token auth without pulling HTTP/API files into core modules.
 */
final class PortalSecrets
{
    public static function mobileTokenSecret(): string
    {
        if (defined('CHAT_JWT_SECRET') && CHAT_JWT_SECRET !== '') {
            return (string) CHAT_JWT_SECRET;
        }
        if (defined('TURN_SECRET') && TURN_SECRET !== '') {
            return (string) TURN_SECRET;
        }
        throw new \RuntimeException('CHAT_JWT_SECRET or TURN_SECRET must be set in /etc/ai-pbx.env');
    }
}
