<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $testingEnv = [
            'APP_ENV' => 'testing',
            'APP_MAINTENANCE_DRIVER' => 'file',
            'BCRYPT_ROUNDS' => '4',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'ARGUS_BUNDLE_SECRET' => 'test-only-bundle-secret-not-for-deployment',
            'ARGUS_EXTERNAL_API_KEY' => 'test-only-external-api-key',
            'ARGUS_WEBHOOK_SECRET' => 'test-only-webhook-secret',
        ];

        foreach ($testingEnv as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $testRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'argus-phpunit-' . getmypid();
        config([
            'argus.base_builds_dir' => $testRoot . DIRECTORY_SEPARATOR . 'base-builds',
            'argus.bundles_dir' => $testRoot . DIRECTORY_SEPARATOR . 'bundles',
            'argus.evidence_dir' => $testRoot . DIRECTORY_SEPARATOR . 'evidence',
        ]);
    }
}
