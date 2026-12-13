<?php

declare(strict_types=1);

namespace LiteCartShippo\LiteCart;

use LiteCartShippo\Client;
use LiteCartShippo\Config;
use LiteCartShippo\Http\CurlHttpClient;

final class ServiceFactory
{
    /**
     * @param array<string, mixed> $settings
     */
    public static function client(array $settings): Client
    {
        return new Client(Config::fromArray($settings), new CurlHttpClient());
    }
}
