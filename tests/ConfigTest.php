<?php

declare(strict_types=1);

namespace LiteCartShippo\Tests;

use InvalidArgumentException;
use LiteCartShippo\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testItBuildsFromLiteCartSettings(): void
    {
        $config = Config::fromArray([
            'api_token' => 'shippo_test_abc',
            'api_base_url' => 'https://example.test/',
            'request_timeout' => '9',
        ]);

        self::assertSame('shippo_test_abc', $config->apiToken());
        self::assertSame('https://example.test', $config->baseUrl());
        self::assertSame(9, $config->timeout());
        self::assertTrue($config->isTestMode());
    }

    public function testLiveTokensAreNotTestMode(): void
    {
        $config = new Config('shippo_live_abc');

        self::assertFalse($config->isTestMode());
        self::assertSame('2018-02-08', $config->apiVersion());
    }

    public function testBlankOptionalSettingsFallBackToDefaults(): void
    {
        $config = Config::fromArray([
            'api_token' => 'shippo_test_abc',
            'api_base_url' => ' ',
            'request_timeout' => '0',
        ]);

        self::assertSame(Config::DEFAULT_BASE_URL, $config->baseUrl());
        self::assertSame(15, $config->timeout());
    }

    public function testATokenIsRequired(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Config('   ');
    }
}
