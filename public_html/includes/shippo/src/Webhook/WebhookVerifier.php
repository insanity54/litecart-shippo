<?php

declare(strict_types=1);

namespace LiteCartShippo\Webhook;

final class WebhookVerifier
{
    public static function verify(?string $providedToken, string $expectedToken): bool
    {
        if ($expectedToken === '') {
            return false;
        }

        if ($providedToken === null || $providedToken === '') {
            return false;
        }

        return hash_equals($expectedToken, $providedToken);
    }
}
