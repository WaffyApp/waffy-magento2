<?php

declare(strict_types=1);

namespace Waffy\Ecommerce\Webhook;

/**
 * HMAC token carried in the URLs a store hands to Waffy (webhook, buyer
 * return), so a request the store did not issue is refused. The platform
 * supplies its own private key; nothing is stored.
 */
class CallbackToken
{
    public static function for(string $key, string $purpose): string
    {
        return hash_hmac('sha256', 'waffy:' . $purpose, $key);
    }

    public static function matches(string $key, string $purpose, string $token): bool
    {
        return $key !== '' && hash_equals(self::for($key, $purpose), $token);
    }
}
