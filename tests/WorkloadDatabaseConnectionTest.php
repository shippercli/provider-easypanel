<?php

declare(strict_types=1);

namespace ShipperCli\ProviderEasyPanel\Tests;

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderEasyPanel\EasyPanelClient;
use ShipperCli\ProviderEasyPanel\EasyPanelProvider;

final class WorkloadDatabaseConnectionTest extends TestCase
{
    public function testWorkloadsAddedAfterTheDatabaseReceiveItsGeneratedConnection(): void
    {
        $services = [];
        $environments = [];
        $client = new EasyPanelClient('https://fixture.test', 'synthetic', transport: static function (string $procedure, array $input) use (&$services, &$environments): array {
            $name = $input['serviceName'] ?? '';
            if ($procedure === 'projects.listProjectsAndServices') {
                $projects = \array_values(\array_unique(\array_column($services, 'projectName')));

                return ['projects' => \array_map(static fn (string $project): array => ['name' => $project], $projects), 'services' => \array_values($services)];
            }
            if (\preg_match('/^(?:services\.(\w+)\.createService|createAppService)$/', $procedure, $matches) === 1) {
                $services[$name] = ['projectName' => $input['projectName'], 'name' => $name, 'type' => $matches[1] ?? 'app'];
                $environments[$name] = $input['env'] ?? '';
            }
            if (\str_ends_with($procedure, '.updateEnv')) {
                $environments[$name] = \is_array($input['env']) ? $input['env']['content'] : $input['env'];
            }
            if (\str_ends_with($procedure, '.inspectService')) {
                return ['env' => $environments[$name]];
            }

            return [];
        });
        $provider = new EasyPanelProvider([
            'url' => 'https://fixture.test', 'auth_token' => 'synthetic', 'automatic_domain' => false,
            'source' => ['type' => 'git', 'repo' => 'https://github.com/example/app.git', 'ref' => 'main', 'path' => '/'],
        ], $client);
        $profile = new class {
            public function name(): string { return 'production'; }
            public function get(string $key): mixed { return null; }
        };

        self::assertTrue($provider->apply($this->project(false), $profile), $provider->getLastError());
        self::assertTrue($provider->apply($this->project(true), $profile), $provider->getLastError());

        $application = \Dotenv\Dotenv::parse($environments['app']);
        self::assertNotSame('', $application['DB_PASSWORD']);
        foreach (['worker-default', 'scheduler'] as $workload) {
            $saved = \Dotenv\Dotenv::parse($environments[$workload]);
            foreach (['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
                self::assertSame($application[$key], $saved[$key] ?? null, $workload.' '.$key);
            }
        }
    }

    private function project(bool $withWorkloads): object
    {
        return new class($withWorkloads) {
            public function __construct(private readonly bool $withWorkloads) {}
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
            /** @return array<string, object> */
            public function queues(): array { return $this->withWorkloads ? ['default' => new class {}] : []; }
            /** @return array<string, object> */
            public function cron(): array { return $this->withWorkloads ? ['daily' => new class {}] : []; }
        };
    }
}
