<?php

declare(strict_types=1);

namespace divengine\tests;

use divengine\ways;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class WaysTest extends TestCase
{
    protected function setUp(): void
    {
        $this->resetWaysState();
        $_GET = [];
        $_SERVER['argv'] = ['phpunit'];
        $_SERVER['argc'] = 1;
        unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['SERVER_SOFTWARE']);
    }

    public function testMatchesArgumentsInWays(): void
    {
        $args = [];

        self::assertTrue(ways::match('/users/{id|is_int}', '/users/42', $args));
        self::assertSame(['id' => '42'], $args);
    }

    public function testInvokesARegisteredClosureAndReturnsData(): void
    {
        ways::listen('get://hello/{name}', function (array $data, array $args): array {
            return [
                'message' => "Hello {$args['name']}",
                'seed' => $data['seed'],
            ];
        });

        $result = ways::invoke('get://hello/Ada', ['seed' => 'ways']);

        self::assertSame('Hello Ada', $result['message']);
        self::assertSame('ways', $result['seed']);
        self::assertSame(1, ways::getTotalExecutions());
    }

    public function testBeforeRunHookCanUpdateControllerData(): void
    {
        ways::listen('/home', function (array $data): array {
            return ['user' => $data['user']];
        }, 'home');

        ways::hook(DIV_WAYS_BEFORE_RUN, 'home', function (array $data): array {
            $data['user'] = 'Peter';
            return $data;
        });

        $result = ways::invoke('/home');

        self::assertSame('Peter', $result['user']);
    }

    public function testAfterRunHookSeesAndChangesTheControllerData(): void
    {
        ways::listen('/home', function (array $data): array {
            return ['user' => 'Ada'];
        }, 'home');

        ways::hook(DIV_WAYS_AFTER_RUN, 'home', function (array $data): array {
            $data['greeting'] = 'Hello ' . $data['user'];
            return $data;
        });

        $result = ways::invoke('/home');

        self::assertSame('Hello Ada', $result['greeting']);
    }

    public function testRuleCanPreventControllerExecution(): void
    {
        ways::rule('deny', static fn (): bool => false);

        ways::listen('/secret', function (): array {
            return ['executed' => true];
        }, [
            ways::PROPERTY_ID => 'secret',
            ways::PROPERTY_RULES => ['deny'],
        ]);

        $result = ways::invoke('/secret');

        self::assertArrayNotHasKey('executed', $result);
        self::assertSame(0, ways::getTotalExecutions());
    }

    public function testRegistryDescribesWaysControllersHooksAndRules(): void
    {
        $line = __LINE__ + 1;
        ways::listen('get://hello/{name}', function (array $data, array $args): array {
            return ['message' => "Hello {$args['name']}"];
        }, [ways::PROPERTY_ID => 'hello', ways::PROPERTY_RULES => ['open']]);
        ways::listen('post-put://items', 'items@Save');
        ways::hook(DIV_WAYS_BEFORE_RUN, 'hello', static fn (array $data): array => $data);
        ways::rule('open', static fn (): bool => true);

        $registry = ways::getRegistry();

        $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
        self::assertSame($composer['version'], $registry['version']);
        self::assertContains(['way' => 'hello/{name}', 'method' => 'GET', 'controller' => 'hello'], $registry['listen']);
        self::assertContains(['way' => 'items/', 'method' => 'POST', 'controller' => 'items@Save'], $registry['listen']);
        self::assertContains(['way' => 'items/', 'method' => 'PUT', 'controller' => 'items@Save'], $registry['listen']);

        $hello = $registry['controllers']['hello'];
        self::assertTrue($hello['is_closure']);
        self::assertSame(['open'], $hello['properties']['rules']);
        self::assertSame(__FILE__, $hello['file']);
        self::assertSame($line, $hello['line']);

        self::assertSame('hello', $registry['hooks'][0]['controller']);
        self::assertSame('before run', $registry['hooks'][0]['moment']);
        self::assertSame(__FILE__, $registry['hooks'][0]['file']);
        self::assertSame(__FILE__, $registry['rules']['open']['file']);

        self::assertNotFalse(json_encode($registry));
    }

    public function testRegistryShowsTheStateOfARun(): void
    {
        ways::listen('/home', static fn (array $data): array => $data, 'home');

        ways::invoke('/home');
        $state = ways::getRegistry()['state'];

        self::assertSame(1, $state['executions']);
        self::assertNotFalse(json_encode($state));
    }

    private function resetWaysState(): void
    {
        $class = new ReflectionClass(ways::class);
        $defaults = $class->getDefaultProperties();

        foreach ($class->getProperties() as $property) {
            if (!$property->isStatic()) {
                continue;
            }

            if (PHP_VERSION_ID < 80100) { // no effect since PHP 8.1, deprecated in 8.5
                $property->setAccessible(true);
            }
            $property->setValue(null, $defaults[$property->getName()] ?? null);
        }
    }
}
