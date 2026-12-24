<?php

declare(strict_types=1);

namespace ShipperCli\ProviderEasyPanel\Tests;

use Dotenv\Dotenv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderEasyPanel\EasyPanelClient;
use ShipperCli\ProviderEasyPanel\EasyPanelProvider;

final class EnvironmentGrowthTest extends TestCase
{
    public function testReapplyKeepsTheApplicationWorkerAndSchedulerEnvironmentsStable(): void
    {
        $services = [];
        $environments = [];
        $client = new EasyPanelClient('https://fixture.test', 'synthetic', transport: static function (string $procedure, array $input) use (&$services, &$environments): array {
            $name = $input['serviceName'] ?? '';
            if ($procedure === 'projects.listProjectsAndServices') {
                return ['projects' => \array_map(static fn (string $project): array => ['name' => $project], \array_unique(\array_values(\array_column($services, 'projectName')))), 'services' => \array_values($services)];
            }
            if (\preg_match('/^(?:services\.(\w+)\.createService|createAppService)$/', $procedure, $matches) === 1) {
                $services[$name] = ['projectName' => $input['projectName'], 'name' => $name, 'type' => $matches[1] ?? 'app'];
                $environments[$name] = $input['env'] ?? '';
            }
            if (\str_ends_with($procedure, '.updateEnv')) {
                $environments[$name] = \is_array($input['env']) ? $input['env']['content'] : $input['env'];
            }

            return \str_ends_with($procedure, '.inspectService') ? ['env' => $environments[$name]] : [];
        });
        $provider = new EasyPanelProvider([
            'url' => 'https://fixture.test', 'auth_token' => 'synthetic', 'automatic_domain' => false,
            'source' => ['type' => 'git', 'repo' => 'https://github.com/example/app.git'],
            'env' => ['APP_ENV' => 'default', 'GREETING' => 'hello "$USER"'],
        ], $client);
        $project = new class {
            public function name(): string { return 'fixture'; }
            /** @return array<string, object> */
            public function queues(): array { return ['default' => new class {}]; }
            /** @return array<string, object> */
            public function cron(): array { return ['daily' => new class {}]; }
        };
        $profile = new class {
            public function name(): string { return 'production'; }
            public function get(string $key): mixed { return $key === 'env' ? ['APP_ENV' => 'production'] : null; }
        };

        self::assertTrue($provider->apply($project, $profile), $provider->getLastError());
        $first = $environments;
        self::assertCount(3, $first);
        for ($run = 0; $run < 3; $run++) {
            self::assertTrue($provider->apply($project, $profile), $provider->getLastError());
        }

        self::assertSame($first, $environments);
    }

    /** @param array<string, string> $expected */
    #[DataProvider('existingEnvironments')]
    public function testChangedValuesReplaceTheirOldLineWithoutAlteringUserValues(string $existing, array $expected, int $assignments): void
    {
        $provider = new EasyPanelProvider(['env' => ['VERSION' => '2']]);
        $profile = new class { public function name(): string { return 'production'; } };
        $method = new \ReflectionMethod($provider, 'environment');

        $environment = $method->invoke($provider, 'fixture', $profile, [], $existing);

        self::assertEquals($expected + ['VERSION' => '2'], \array_intersect_key(Dotenv::parse($environment), $expected + ['VERSION' => true]));
        self::assertSame($assignments, \preg_match_all('/^VERSION=/m', $environment), $environment);
        self::assertSame($environment, $method->invoke($provider, 'fixture', $profile, [], $environment));
    }

    /** @return iterable<string, array{string, array<string, string>, int}> */
    public static function existingEnvironments(): iterable
    {
        yield 'duplicates left by earlier releases' => ["VERSION=0\n# keep me\nUSER_KEY=kept\nVERSION=1", ['USER_KEY' => 'kept'], 1];
        yield 'reference to the old value' => ["VERSION=1\nLABEL=\${VERSION}", ['LABEL' => '1'], 2];
        yield 'assignment inside a multiline value' => ["NOTE=\"first\nVERSION=1\nlast\"", ['NOTE' => "first\nVERSION=1\nlast"], 2];
        yield 'comment repeated in the configuration' => ["# note\nVERSION=1\n# note", [], 1];
        yield 'multiline value being replaced' => ["VERSION=\"a\nb\"\nUSER_KEY=kept", ['USER_KEY' => 'kept'], 2];
    }
}
