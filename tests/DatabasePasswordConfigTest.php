<?php

declare(strict_types=1);

namespace ShipperCli\ProviderEasyPanel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderEasyPanel\EasyPanelClient;
use ShipperCli\ProviderEasyPanel\EasyPanelProvider;

final class DatabasePasswordConfigTest extends TestCase
{
    #[DataProvider('invalidPasswords')]
    public function testUnusableConfiguredPasswordsFailBeforeAnyRequest(string $key, mixed $value): void
    {
        $calls = [];
        $provider = $this->provider([$key => $value], $calls);

        self::assertFalse($provider->apply($this->project(), $this->profile()));
        self::assertSame("EasyPanel {$key} must be a nonempty string when configured.", $provider->getLastError());
        self::assertTrue($provider->plan($this->project(), $this->profile())['blocked']);
        self::assertSame([], $calls);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidPasswords(): iterable
    {
        foreach (['database_password', 'database_root_password'] as $key) {
            yield $key.' empty' => [$key, ''];
            yield $key.' boolean' => [$key, true];
            yield $key.' list' => [$key, ['secret']];
        }
    }

    public function testUsablePasswordsRemainAccepted(): void
    {
        $calls = [];
        foreach (['literal', 12345, null] as $value) {
            self::assertSame([], $this->provider(['database_password' => $value, 'database_root_password' => $value], $calls)->validate($this->project(), $this->profile()));
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $calls
     */
    private function provider(array $config, array &$calls): EasyPanelProvider
    {
        $config += [
            'url' => 'https://fixture.test', 'auth_token' => 'synthetic', 'automatic_domain' => false,
            'source' => ['type' => 'image', 'image' => 'nginx:alpine'],
        ];

        return new EasyPanelProvider($config, new EasyPanelClient('https://fixture.test', 'synthetic', transport: static function (string $procedure) use (&$calls): array {
            $calls[] = $procedure;

            return $procedure === 'projects.listProjectsAndServices' ? ['projects' => [], 'services' => []] : ['env' => ''];
        }));
    }

    private function project(): object
    {
        return new class {
            public function name(): string { return 'fixture'; }
            /** @return list<object> */
            public function databases(): array
            {
                return [new class {
                    public function name(): string { return 'main'; }
                    public function user(): string { return 'main'; }
                    public function type(): string { return 'mysql'; }
                }];
            }
        };
    }

    private function profile(): object
    {
        return new class {
            public function name(): string { return 'production'; }
            public function get(string $key): mixed { return null; }
        };
    }
}
