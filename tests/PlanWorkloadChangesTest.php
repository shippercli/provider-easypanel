<?php

declare(strict_types=1);

namespace ShipperCli\ProviderEasyPanel\Tests;

use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderEasyPanel\EasyPanelClient;
use ShipperCli\ProviderEasyPanel\EasyPanelProvider;

final class PlanWorkloadChangesTest extends TestCase
{
    /** @var list<string> */
    private array $writes = [];

    public function testPlanListsDeclaredWorkloadsAndTheOwnedServicesApplyDeletes(): void
    {
        $provider = $this->provider(true, 'box', true);

        $plan = $provider->plan($this->project(), $this->profile());

        self::assertFalse($plan['blocked'], \implode("\n", $plan['actions']));
        self::assertSame([
            'Create or reuse mysql database service: db-main',
            'Create or update queue worker service: worker-default',
            'Delete owned worker service, no longer declared: worker-old',
            'Delete owned scheduler service: no cron jobs are declared',
            'Delete database and its data, no longer declared: db-old',
        ], \array_values(\array_filter($plan['actions'], static fn (string $action): bool => \preg_match('/worker|scheduler|database/', $action) === 1)));
        self::assertSame([], $this->writes);

        self::assertTrue($provider->apply($this->project(), $this->profile()), $provider->getLastError());
        self::assertSame(
            ['services.mysql.destroyService:db-old', 'services.app.destroyService:worker-old', 'services.box.destroyService:scheduler'],
            \array_values(\array_filter($this->writes, static fn (string $write): bool => \str_contains($write, 'destroy'))),
        );
    }

    public function testUndeclaredDatabaseIsKeptWithoutReconciliation(): void
    {
        $provider = $this->provider(true, 'box', false);
        $actions = $provider->plan($this->project(), $this->profile())['actions'];

        self::assertSame(
            ['Keep database, no longer declared: db-old (set reconcile_databases: true to delete it)'],
            \array_values(\array_filter($actions, static fn (string $action): bool => \str_contains($action, 'db-old'))),
        );
        self::assertTrue($provider->apply($this->project(), $this->profile()), $provider->getLastError());
        self::assertNotContains('services.mysql.destroyService:db-old', $this->writes);
    }

    public function testDestroyDeletesDeclaredDatabasesAndUndeclaredOnesOnlyWithReconciliation(): void
    {
        foreach ([false, true] as $reconcile) {
            $this->writes = [];
            $provider = $this->provider(true, 'box', $reconcile, ['db-main']);

            self::assertTrue($provider->destroy($this->project(), $this->profile()), $provider->getLastError());
            self::assertContains('services.app.destroyService:app', $this->writes);
            self::assertContains('services.mysql.destroyService:db-main', $this->writes);
            self::assertSame($reconcile, \in_array('services.mysql.destroyService:db-old', $this->writes, true));
            self::assertNotContains('services.mysql.destroyService:db-manual', $this->writes);
        }
    }

    public function testUnownedSchedulerBlocksPlanAndApplyBeforeAnyWrite(): void
    {
        foreach ([[false, 'box'], [true, 'app']] as [$owned, $type]) {
            $provider = $this->provider($owned, $type, false);

            self::assertTrue($provider->plan($this->project(), $this->profile())['blocked']);
            self::assertFalse($provider->apply($this->project(), $this->profile()));
            self::assertStringContainsString('scheduler', $provider->getLastError());
            self::assertSame([], $this->writes);
        }
    }

    /** @param list<string> $createdDatabases */
    private function provider(bool $schedulerOwned, string $schedulerType, bool $reconcile, array $createdDatabases = []): EasyPanelProvider
    {
        $config = [
            'url' => 'https://fixture.test', 'auth_token' => 'synthetic', 'automatic_domain' => false, 'reconcile_databases' => $reconcile,
            'source' => ['type' => 'image', 'image' => 'nginx:alpine'],
        ];
        $name = (new \ReflectionMethod(EasyPanelProvider::class, 'managedProjectName'))->invoke(new EasyPanelProvider($config), $this->project(), $this->profile());
        $hash = static fn (string $database): string => (new \ReflectionMethod(EasyPanelProvider::class, 'databaseScopeHash'))->invoke(new EasyPanelProvider($config), $name, $database);
        $owner = "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT={$name}";
        $services = ['app' => 'app', 'worker-old' => 'app', 'worker-manual' => 'app', 'scheduler' => $schedulerType, 'db-old' => 'mysql', 'db-manual' => 'mysql'];
        $environments = [
            'app' => $owner,
            'worker-old' => $owner."\nSHIPPERCLI_MANAGED_WORKER=worker-old",
            'worker-manual' => 'MANUAL=1',
            'scheduler' => $schedulerOwned ? $owner."\nSHIPPERCLI_MANAGED_CRON=scheduler" : 'MANUAL=1',
            'db-old' => $owner."\nSHIPPERCLI_DATABASE_CREATED={$hash('db-old')}",
            'db-manual' => 'MANUAL=1',
        ];
        foreach ($createdDatabases as $database) {
            $services[$database] = 'mysql';
            $environments[$database] = $owner."\nSHIPPERCLI_DATABASE_CREATED={$hash($database)}";
        }
        $client = new EasyPanelClient('https://fixture.test', 'synthetic', transport: function (string $procedure, array $input) use (&$services, &$environments, $name): array {
            $service = $input['serviceName'] ?? '';
            if ($procedure === 'projects.listProjectsAndServices') {
                return ['projects' => [['name' => $name]], 'services' => \array_map(
                    static fn (string $key, string $type): array => ['projectName' => $name, 'name' => $key, 'type' => $type],
                    \array_keys($services),
                    $services,
                )];
            }
            if (\str_ends_with($procedure, '.inspectService')) {
                return ['env' => $environments[$service]];
            }
            $this->writes[] = $procedure.':'.$service;
            if (\preg_match('/^(?:services\.(\w+)\.createService|createAppService)$/', $procedure, $matches) === 1) {
                $services[$service] = $matches[1] ?? 'app';
                $environments[$service] = $input['env'] ?? '';
            } elseif (\str_ends_with($procedure, '.updateEnv')) {
                $environments[$service] = $input['env'];
            } elseif (\str_ends_with($procedure, '.destroyService')) {
                unset($services[$service]);
            }

            return [];
        });

        return new EasyPanelProvider($config, $client);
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
            /** @return array<string, object> */
            public function queues(): array { return ['default' => new class {}]; }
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
