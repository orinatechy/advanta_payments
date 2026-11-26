<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $application = parent::createApplication();
        $defaultConnection = $application['config']->get('database.default');
        $testConnection = $application['config']->get('database.connections.testing');
        $applicationConnections = $application['config']->get('database.connections');

        if ($defaultConnection !== 'testing' || ($testConnection['driver'] ?? null) !== 'mariadb') {
            throw new RuntimeException('Feature tests must use the dedicated MariaDB testing connection.');
        }

        if (($testConnection['database'] ?? null) !== 'advantapayments_testing') {
            throw new RuntimeException('Feature tests must use the advantapayments_testing database.');
        }

        $databaseFromUrl = static function (?string $url): ?string {
            if ($url === null || $url === '') {
                return null;
            }

            $path = parse_url($url, PHP_URL_PATH);

            return is_string($path) ? trim(rawurldecode($path), '/') : null;
        };

        if (($testConnection['url'] ?? null) !== null
            && $testConnection['url'] !== ''
            && $databaseFromUrl($testConnection['url']) !== $testConnection['database']) {
            throw new RuntimeException('The MariaDB testing URL must point to the advantapayments_testing database.');
        }

        foreach (['mysql', 'mariadb'] as $applicationConnectionName) {
            $applicationConnection = $applicationConnections[$applicationConnectionName] ?? [];
            $applicationDatabase = $databaseFromUrl($applicationConnection['url'] ?? null)
                ?? ($applicationConnection['database'] ?? null);

            if ($applicationDatabase === $testConnection['database']) {
                throw new RuntimeException('The MariaDB testing database must be separate from the application database.');
            }

            $application['config']->set("database.connections.{$applicationConnectionName}", array_replace(
                $applicationConnection,
                [
                    'url' => null,
                    'host' => $testConnection['host'],
                    'port' => $testConnection['port'],
                    'database' => $testConnection['database'],
                    'username' => $testConnection['username'],
                    'password' => $testConnection['password'],
                    'unix_socket' => $testConnection['unix_socket'],
                    'charset' => $testConnection['charset'],
                    'collation' => $testConnection['collation'],
                ],
            ));
        }

        return $application;
    }

    public function call(
        mixed $method,
        mixed $uri,
        mixed $parameters = [],
        mixed $cookies = [],
        mixed $files = [],
        mixed $server = [],
        mixed $content = null,
    ): TestResponse {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $sessionCookie = $response->getCookie(config('session.cookie'));

        if ($sessionCookie !== null) {
            $this->withCookie($sessionCookie->getName(), $sessionCookie->getValue());
        }

        return $response;
    }
}
