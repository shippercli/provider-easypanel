<?php

declare(strict_types=1);

namespace ShipperCli\ProviderEasyPanel\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ShipperCli\Contracts\CapabilityManifest;
use ShipperCli\Contracts\DeploymentLogsProviderInterface;
use ShipperCli\Contracts\DeploymentStatusProviderInterface;
use ShipperCli\ProviderEasyPanel\EasyPanelClient;
use ShipperCli\ProviderEasyPanel\EasyPanelProvider;

final class EasyPanelProviderTest extends TestCase
{
    public function test_capability_manifest_conforms_to_the_shared_contract(): void
    {
        $capabilities = (new EasyPanelProvider())->capabilities();

        self::assertSame($capabilities, CapabilityManifest::from($capabilities)->toArray());
    }

    public function test_provider_exposes_the_core_logs_and_status_contracts(): void
    {
        $provider = new EasyPanelProvider();

        self::assertInstanceOf(DeploymentLogsProviderInterface::class, $provider);
        self::assertInstanceOf(DeploymentStatusProviderInterface::class, $provider);
    }

    public function test_orphan_cleanup_lists_only_owned_preview_service_domains(): void
    {
        $prefix = 'shippercli-demo-provider-preview-';
        $first = $prefix.substr(hash('sha256', '["provider","preview","pr-1.example.com"]'), 0, 20);
        $second = $prefix.substr(hash('sha256', '["provider","preview","pr-2.example.com"]'), 0, 20);
        $legacy = $prefix.'b7806089dcff5c6cd25c';
        $bindings = [$first => 'pr-1.example.com', $second => 'pr-2.example.com', $legacy => 'pr-3.example.com'];
        $destroyed = [];
        $additionalHost = false;
        $databases = [$first => true, $second => true];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$bindings, &$destroyed, &$databases, &$additionalHost, $first): mixed {
                $projectName = $input['projectName'] ?? '';
                if ($procedure === 'services.postgres.destroyService') {
                    $destroyed[] = $projectName.'/db-main';
                    unset($databases[$projectName]);

                    return [];
                }
                if ($procedure === 'services.app.destroyService') {
                    $destroyed[] = $projectName;
                    unset($bindings[$projectName]);

                    return [];
                }

                return match ($procedure) {
                    'projects.listProjectsAndServices' => [
                        'projects' => array_map(static fn (string $name): array => ['name' => $name], array_keys($bindings)),
                        'services' => [
                            ...array_map(static fn (string $name): array => [
                                'projectName' => $name,
                                'name' => 'web',
                                'type' => 'app',
                            ], array_keys($bindings)),
                            ...array_map(static fn (string $name): array => [
                                'projectName' => $name,
                                'name' => 'db-main',
                                'type' => 'postgres',
                            ], array_keys($databases)),
                        ],
                    ],
                    'services.app.inspectService' => [
                        'env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=".$projectName,
                    ],
                    'services.postgres.inspectService' => [
                        'env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=".$projectName
                            ."\nSHIPPERCLI_DATABASE_CREATED=".substr(hash('sha256', json_encode([$projectName, 'db-main'], JSON_THROW_ON_ERROR)), 0, 24),
                    ],
                    'domains.listDomains' => [
                        ['host' => $bindings[$projectName]],
                        ...($additionalHost && $projectName === $first ? [['host' => 'other.example.com']] : []),
                    ],
                    default => [],
                };
            },
        );
        $provider = new EasyPanelProvider($this->config() + ['destroy_project' => false], $client);
        $profile = new class {
            public function name(): string { return 'preview'; }
            public function get(string $key): mixed { return $key === 'domain' ? 'pr-${GITHUB_PR_NUMBER}.example.com' : null; }
        };
        $project = new class {
            public function name(): string { return 'provider'; }
            public function databases(): array
            {
                return [new class {
                    public function name(): string { return 'main'; }
                }];
            }
        };

        $sites = $provider->listSites($project, $profile);

        self::assertSame(['pr-1.example.com', 'pr-2.example.com'], array_column($sites, 'domain'));
        self::assertNotSame($sites[0]['site_id'], $sites[1]['site_id']);
        $additionalHost = true;
        self::assertFalse($provider->deleteSiteWithDatabases($project, $profile, $sites[0]['site_id']));
        self::assertSame([], $destroyed);
        $additionalHost = false;
        self::assertTrue($provider->deleteSiteWithDatabases($project, $profile, $sites[0]['site_id']), $provider->getLastError());
        self::assertSame([$first.'/db-main', $first], $destroyed);
        self::assertSame([$second => true], $databases);
        self::assertSame([$sites[1]], $provider->listSites($project, $profile));
        self::assertArrayHasKey($legacy, $bindings);
    }

    public function test_logs_query_uses_the_derived_managed_service(): void
    {
        $calls = [];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$calls): mixed {
                $calls[] = [$procedure, $input];
                return ['logs' => [
                    ['message' => 'ready', 'stream' => 'stdout'],
                    ['text' => 'started'],
                    ['timestamp' => '2026-09-27T10:00:00Z', 'stream' => 'stdout'],
                ]];
            },
        );
        $provider = new EasyPanelProvider($this->config(), $client);

        self::assertSame(
            ['ready', 'started', '{"timestamp":"2026-09-27T10:00:00Z","stream":"stdout"}'],
            $provider->logs($this->project(), $this->profile(), 25),
        );
        self::assertSame('logs.queryServiceLogs', $calls[0][0]);
        self::assertSame('shippercli-demo-provider-v1-811454f76c57a1580028', $calls[0][1]['projectName']);
        self::assertSame('web', $calls[0][1]['serviceName']);
        self::assertSame(25, $calls[0][1]['limit']);
    }

    public function test_logs_limit_is_clamped_to_the_api_maximum(): void
    {
        $calls = [];
        $client = new EasyPanelClient('https://panel.example.com', 'token', transport: static function (string $procedure, array $input) use (&$calls): array {
            $calls[] = [$procedure, $input];
            return ['logs' => []];
        });

        (new EasyPanelProvider($this->config(), $client))->logs($this->project(), $this->profile(), 5000);

        self::assertSame(1000, $calls[0][1]['limit']);
    }

    public function test_status_inspects_the_derived_managed_service(): void
    {
        $calls = [];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$calls): mixed {
                $calls[] = [$procedure, $input];

                return match ($procedure) {
                    'projects.listProjectsAndServices' => [
                        'projects' => [['name' => 'shippercli-demo-provider-v1-811454f76c57a1580028']],
                        'services' => [[
                            'projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028',
                            'name' => 'web',
                            'type' => 'app',
                        ]],
                    ],
                    'services.app.inspectService' => [
                        'status' => 'running',
                        'image' => 'example/app:latest',
                    ],
                    default => [],
                };
            },
        );
        $provider = new EasyPanelProvider($this->config(), $client);

        self::assertSame([
            'provider' => 'easypanel',
            'state' => 'running',
            'project' => 'shippercli-demo-provider-v1-811454f76c57a1580028',
            'service' => 'web',
        ], $provider->status($this->project(), $this->profile()));
        self::assertSame('projects.listProjectsAndServices', $calls[0][0]);
        self::assertSame('services.app.inspectService', $calls[1][0]);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true, 'demo.shippercli.com'])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, 'demo.shippercli.com'])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, null])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, null, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, null, true, true])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, null, true, false, false])]
    public function test_apply_creates_and_deploys_only_the_derived_managed_resources(
        bool $persistsOwnership,
        ?string $domain,
        bool $automaticDomain = true,
        bool $existingDomain = false,
        bool $settingsAvailable = true,
    ): void
    {
        $calls = [];
        $savedEnvironments = [];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$savedEnvironments, &$calls, $persistsOwnership, $existingDomain, $settingsAvailable): mixed {
                $calls[] = [$procedure, $input];
                if ($procedure === 'createAppService') $savedEnvironments[$input['serviceName']] = $persistsOwnership ? $input['env'] : '';
                if ($procedure === 'services.app.updateEnv') $savedEnvironments[$input['serviceName']] = $input['env'];
                if ($procedure === 'services.app.inspectService' && array_key_exists($input['serviceName'], $savedEnvironments)) return ['env' => $savedEnvironments[$input['serviceName']]];

                return match ($procedure) {
                    'projects.listProjectsAndServices' => ['projects' => [], 'services' => []],
                    'domains.listDomains' => $existingDomain ? [['host' => 'existing.example.com']] : [],
                    'getServiceDomain' => $settingsAvailable ? ['defaultServiceDomain' => 'services.example.com']
                        : throw new \RuntimeException('Missing settings endpoint', 404),
                    default => null,
                };
            },
        );
        $provider = new EasyPanelProvider([...$this->config(), 'automatic_domain' => $automaticDomain], $client);

        self::assertSame($persistsOwnership, $provider->apply($this->project(), $this->profile($domain)));
        if (! $persistsOwnership) {
            self::assertSame(['projects.listProjectsAndServices', 'projects.createProject', 'createAppService', 'services.app.inspectService'], \array_column($calls, 0));
            return;
        }
        $looksUpSettings = $domain === null && $automaticDomain && ! $existingDomain;
        $createsDomain = $domain !== null || ($looksUpSettings && $settingsAvailable);
        self::assertSame([
            'projects.listProjectsAndServices',
            'projects.createProject',
            'createAppService',
            'services.app.inspectService',
            'services.app.updateSourceImage',
            'services.app.updateEnv',
            'services.app.inspectService',
            'projects.listProjectsAndServices',
            'projects.listProjectsAndServices',
            ...($domain !== null || $automaticDomain ? ['domains.listDomains'] : []),
            ...($looksUpSettings ? ['getServiceDomain'] : []),
            ...($createsDomain ? ['domains.createDomain'] : []),
            'services.app.deployService',
        ], \array_column($calls, 0));
        self::assertSame('shippercli-demo-provider-v1-811454f76c57a1580028', $calls[1][1]['name']);
        self::assertSame('shippercli-demo-provider-v1-811454f76c57a1580028', $calls[2][1]['projectName']);
        self::assertSame("SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028", $calls[2][1]['env']);
        self::assertStringContainsString('SHIPPERCLI_MANAGED=1', $calls[5][1]['env']);
        self::assertStringContainsString('SHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028', $calls[5][1]['env']);
        if ($createsDomain) {
            $binding = $calls[$looksUpSettings ? 11 : 10][1];
            self::assertSame($domain ?? 'web-shippercli-demo-provider-v1-811454f76c57a1580028.services.example.com', $binding['host']);
        }
    }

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

        self::assertTrue($provider->apply($this->connectionProject(false), $profile), $provider->getLastError());
        self::assertTrue($provider->apply($this->connectionProject(true), $profile), $provider->getLastError());

        $application = \Dotenv\Dotenv::parse($environments['app']);
        self::assertNotSame('', $application['DB_PASSWORD']);
        foreach (['worker-default', 'scheduler'] as $workload) {
            $saved = \Dotenv\Dotenv::parse($environments[$workload]);
            foreach (['DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $key) {
                self::assertSame($application[$key], $saved[$key] ?? null, $workload.' '.$key);
            }
        }
    }

    private function connectionProject(bool $withWorkloads): object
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

    #[\PHPUnit\Framework\Attributes\TestWith(['demo.shippercli.com'])]
    #[\PHPUnit\Framework\Attributes\TestWith([null])]
    public function test_apply_retry_rejects_a_saved_domain_with_the_wrong_destination(?string $domain): void
    {
        $projectName = 'shippercli-demo-provider-v1-811454f76c57a1580028';
        $environment = "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=".$projectName;
        $binding = null;
        $calls = [];
        $client = new EasyPanelClient('https://panel.example.com', 'token',
            transport: static function (string $procedure, array $input) use ($projectName, &$environment, &$binding, &$calls): mixed {
                $calls[] = $procedure;
                if ($procedure === 'services.app.updateEnv') {
                    $environment = $input['env'];
                }
                if ($procedure === 'domains.createDomain') {
                    $binding = $input;
                    $binding['serviceDestination']['port'] = 8080;

                    return new \stdClass();
                }

                return match ($procedure) {
                    'projects.listProjectsAndServices' => [
                        'projects' => [['name' => $projectName]],
                        'services' => [['projectName' => $projectName, 'name' => 'web', 'type' => 'app']],
                    ],
                    'services.app.inspectService' => ['env' => $environment],
                    'getServiceDomain' => ['defaultServiceDomain' => 'services.example.com'],
                    'domains.listDomains' => $binding === null ? [] : [
                        $binding,
                        ['host' => 'web-'.$projectName.'.unrelated.example.com', 'path' => '/', 'https' => false],
                    ],
                    default => null,
                };
            },
        );
        $provider = new EasyPanelProvider($this->config(), $client);
        $project = $this->project();
        $profile = $this->profile($domain);

        self::assertFalse($provider->apply($project, $profile));
        self::assertStringContainsString('did not persist the requested HTTPS binding', $provider->getLastError());
        self::assertFalse($provider->apply($project, $profile));
        self::assertStringContainsString('does not match the requested HTTPS binding', $provider->getLastError());
        self::assertNotContains('services.app.deployService', $calls);
        self::assertSame(1, count(array_keys($calls, 'domains.createDomain', true)));

        $binding['serviceDestination']['port'] = 80;
        self::assertTrue($provider->apply($project, $profile), $provider->getLastError());
        self::assertContains('services.app.deployService', $calls);
        self::assertSame(1, count(array_keys($calls, 'domains.createDomain', true)));
    }

    public function test_apply_removes_an_owned_worker_removed_from_configuration(): void
    {
        $calls = [];
        $savedEnvironments = [];
        $removed = false;
        $client = new EasyPanelClient('https://panel.example.com', 'token', transport: static function (string $procedure, array $input) use (&$savedEnvironments, &$calls, &$removed): mixed {
            $calls[] = [$procedure, $input];
                if ($procedure === 'services.app.updateEnv') $savedEnvironments[$input['serviceName']] = $input['env'];
                if ($procedure === 'services.app.inspectService' && array_key_exists($input['serviceName'], $savedEnvironments)) return ['env' => $savedEnvironments[$input['serviceName']]];
            if ($procedure === 'services.app.destroyService') $removed = true;

            return match ($procedure) {
                'projects.listProjectsAndServices' => [
                    'projects' => [['name' => 'shippercli-demo-provider-v1-811454f76c57a1580028']],
                    'services' => [
                        ['projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028', 'name' => 'web', 'type' => 'app'],
                        ...($removed ? [] : [['projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028', 'name' => 'worker-old', 'type' => 'app']]),
                    ],
                ],
                'services.app.inspectService' => ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028\nSHIPPERCLI_MANAGED_WORKER=worker-old"],
                'domains.listDomains' => [],
                default => null,
            };
        });
        $project = new class {


    public function name(): string { return 'provider'; }
            public function repository(): array { return []; }
            public function hasSection(string $section): bool { return $section === 'queues'; }
            public function queues(): array { return []; }
        };

        self::assertTrue((new EasyPanelProvider($this->config(), $client))->apply($project, $this->profile()));
        self::assertContains('services.app.destroyService', \array_column($calls, 0));
    }

    public function test_apply_can_reconcile_an_owned_database_when_explicitly_enabled(): void
    {
        $calls = [];
        $savedEnvironments = [];
        $removed = false;
        $client = new EasyPanelClient('https://panel.example.com', 'token', transport: static function (string $procedure, array $input) use (&$savedEnvironments, &$calls, &$removed): mixed {
            $calls[] = [$procedure, $input];
                if ($procedure === 'services.app.updateEnv') $savedEnvironments[$input['serviceName']] = $input['env'];
                if ($procedure === 'services.app.inspectService' && array_key_exists($input['serviceName'], $savedEnvironments)) return ['env' => $savedEnvironments[$input['serviceName']]];
            if ($procedure === 'services.postgres.destroyService') $removed = true;

            return match ($procedure) {
                'projects.listProjectsAndServices' => [
                    'projects' => [['name' => 'shippercli-demo-provider-v1-811454f76c57a1580028']],
                    'services' => [
                        ['projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028', 'name' => 'web', 'type' => 'app'],
                        ...($removed ? [] : [['projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028', 'name' => 'db-old', 'type' => 'postgres']]),
                    ],
                ],
                'services.postgres.inspectService' => ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028\nSHIPPERCLI_DATABASE_CREATED=".substr(hash('sha256', json_encode(['shippercli-demo-provider-v1-811454f76c57a1580028', 'db-old'], JSON_THROW_ON_ERROR)), 0, 24)],
                'services.app.inspectService' => ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028"],
                'domains.listDomains' => [],
                default => null,
            };
        });
        $project = new class {


    public function name(): string { return 'provider'; }
            public function repository(): array { return []; }
            public function hasSection(string $section): bool { return $section === 'databases'; }
            public function databases(): array { return []; }
        };
        $provider = new EasyPanelProvider([...$this->config(), 'reconcile_databases' => true], $client);

        self::assertTrue($provider->apply($project, $this->profile()));
        self::assertContains('services.postgres.destroyService', \array_column($calls, 0));
    }

    public function test_apply_provisions_a_configured_database_service(): void
    {
        $calls = [];
        $environment = '';
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$calls, &$environment): mixed {
                $calls[] = [$procedure, $input];
                if (in_array($procedure, ['createAppService', 'services.app.updateEnv'], true)) $environment = $input['env'];

                return match ($procedure) {
                    'projects.listProjectsAndServices' => ['projects' => [], 'services' => []],
                    'domains.listDomains' => [],
                    'services.app.inspectService' => ['env' => $environment],
                    default => null,
                };
            },
        );
        $project = new class {
            public function name(): string { return 'provider'; }
            public function repository(): array { return []; }
            public function databases(): array { return [new class {
                public function name(): string { return 'main'; }
                public function user(): string { return 'app'; }
                public function type(): string { return 'postgresql'; }
            }]; }
        };
        $provider = new EasyPanelProvider($this->config(), $client);

        self::assertTrue($provider->apply($project, $this->profile()));
        $databaseCall = $calls[array_search('services.postgres.createService', array_column($calls, 0), true)];
        self::assertSame('db-main', $databaseCall[1]['serviceName']);
        self::assertSame('app', $databaseCall[1]['user']);
        self::assertSame('main', $databaseCall[1]['databaseName']);
        self::assertStringContainsString('SHIPPERCLI_MANAGED=1', $databaseCall[1]['env']);
        $environmentCalls = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'services.app.updateEnv'));
        self::assertStringContainsString('DB_PASSWORD=', $environmentCalls[0][1]['env']);
    }

    #[TestWith(['postgresql', 'postgres', 'shipper'])]
    #[TestWith(['redis', 'redis', 'default'])]
    public function test_apply_reuses_an_existing_database(string $type, string $serviceType, string $expectedUsername): void
    {
        $calls = [];
        $savedEnvironments = [];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$savedEnvironments, &$calls, $serviceType): mixed {
                $calls[] = [$procedure, $input];
                if ($procedure === 'services.app.updateEnv') $savedEnvironments[$input['serviceName']] = $input['env'];
                if ($procedure === 'services.app.inspectService' && array_key_exists($input['serviceName'], $savedEnvironments)) return ['env' => $savedEnvironments[$input['serviceName']]];

                return match ($procedure) {
                    'projects.listProjectsAndServices' => [
                        'projects' => [['name' => 'shippercli-demo-provider-v1-811454f76c57a1580028']],
                        'services' => [
                            ['projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028', 'name' => 'web', 'type' => 'app'],
                            ['projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028', 'name' => 'db-main', 'type' => $serviceType],
                        ],
                    ],
                    'services.app.inspectService' => ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028\nDB_HOST=db-main\nDB_DATABASE=main\nDB_USERNAME=shipper\nDB_PASSWORD=retained-secret"],
                    "services.{$serviceType}.inspectService" => ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028\nSHIPPERCLI_DATABASE_CREATED=".substr(hash('sha256', json_encode(['shippercli-demo-provider-v1-811454f76c57a1580028', 'db-main'], JSON_THROW_ON_ERROR)), 0, 24)],
                    'domains.listDomains' => [],
                    default => null,
                };
            },
        );
        $project = new class($type) {
            public function __construct(private readonly string $type) {}
            public function name(): string { return 'provider'; }
            public function repository(): array { return []; }
            public function databases(): array { return [new class($this->type) {
                public function __construct(private readonly string $type) {}
                public function name(): string { return 'main'; }
                public function type(): string { return $this->type; }
            }]; }
        };

        self::assertTrue((new EasyPanelProvider($this->config(), $client))->apply($project, $this->profile()));
        self::assertNotContains("services.{$serviceType}.createService", array_column($calls, 0));
        $updates = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'services.app.updateEnv'));
        self::assertCount(1, $updates);
        self::assertStringContainsString('DB_PASSWORD=retained-secret', $updates[0][1]['env']);
        self::assertSame($expectedUsername, \Dotenv\Dotenv::parse($updates[0][1]['env'])['DB_USERNAME']);
        self::assertStringContainsString('DB_HOST=db-main', $updates[0][1]['env']);
    }

    public function test_apply_translates_named_cron_frequency_to_an_easy_panel_expression(): void
    {
        $calls = [];
        $savedEnvironments = [];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$savedEnvironments, &$calls): mixed {
                $calls[] = [$procedure, $input];
                if (in_array($procedure, ['createAppService', 'services.app.updateEnv', 'services.box.updateEnv'], true)) $savedEnvironments[$input['serviceName']] = $input['env'];
                if (in_array($procedure, ['services.app.inspectService', 'services.box.inspectService'], true) && array_key_exists($input['serviceName'], $savedEnvironments)) return ['env' => $savedEnvironments[$input['serviceName']]];

                return match ($procedure) {
                    'projects.listProjectsAndServices' => ['projects' => [], 'services' => []],
                    'domains.listDomains' => [],
                    default => null,
                };
            },
        );
        $project = new class {
            public function name(): string { return 'provider'; }
            public function repository(): array { return []; }
            public function cron(): array { return ['nightly' => new class {
                public function command(): string { return 'php artisan schedule:run'; }
                public function frequency(): string { return 'daily'; }
                public function enabled(): bool { return true; }
            }]; }
        };
        $config = [
            ...$this->config(),
            'source' => ['type' => 'git', 'repo' => 'https://github.com/example/app.git'],
        ];

        self::assertTrue((new EasyPanelProvider($config, $client))->apply($project, $this->profile()));

        $scriptCall = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'services.box.updateScripts'));
        self::assertCount(1, $scriptCall);
        self::assertSame('0 0 * * *', $scriptCall[0][1]['scripts'][0]['schedule']);
        self::assertSame('php artisan schedule:run', $scriptCall[0][1]['scripts'][0]['content']);
        self::assertNotEmpty($scriptCall[0][1]['scripts'][0]['webhookToken']);
        $cloneCalls = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'gitBoxClone'));
        self::assertCount(1, $cloneCalls);
        self::assertFalse($cloneCalls[0][1]['private']);
        $procedures = array_column($calls, 0);
        self::assertContains('services.box.updateEnv', $procedures);
        self::assertContains('initBoxService', $procedures);
        self::assertLessThan(array_search('initBoxService', $procedures, true), array_search('services.box.updateEnv', $procedures, true));
        self::assertLessThan(array_search('gitBoxClone', $procedures, true), array_search('initBoxService', $procedures, true));
    }

    public function test_apply_refuses_an_unmanaged_service_before_any_mutation(): void
    {
        $calls = [];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$calls): mixed {
                $calls[] = [$procedure, $input];

                return match ($procedure) {
                    'projects.listProjectsAndServices' => [
                        'projects' => [['name' => 'shippercli-demo-provider-v1-811454f76c57a1580028']],
                        'services' => [[
                            'projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028',
                            'name' => 'web',
                            'type' => 'app',
                        ]],
                    ],
                    'services.app.inspectService' => ['env' => 'APP_ENV=production'],
                    default => null,
                };
            },
        );
        $provider = new EasyPanelProvider($this->config(), $client);

        self::assertFalse($provider->apply($this->project(), $this->profile()));
        self::assertStringContainsString('without Shipper ownership markers', $provider->getLastError());
        self::assertSame(['projects.listProjectsAndServices', 'services.app.inspectService'], \array_column($calls, 0));
    }

    public function test_destroy_refuses_a_service_without_ownership_markers(): void
    {
        $calls = [];
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$calls): mixed {
                $calls[] = [$procedure, $input];

                return match ($procedure) {
                    'projects.listProjectsAndServices' => [
                        'projects' => [['name' => 'shippercli-demo-provider-v1-811454f76c57a1580028']],
                        'services' => [[
                            'projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028',
                            'name' => 'web',
                            'type' => 'app',
                        ]],
                    ],
                    'services.app.inspectService' => ['env' => 'APP_ENV=production'],
                    default => null,
                };
            },
        );
        $provider = new EasyPanelProvider($this->config(), $client);

        self::assertFalse($provider->destroy($this->project(), $this->profile()));
        self::assertStringContainsString('without Shipper ownership markers', $provider->getLastError());
        self::assertNotContains('services.app.destroyService', \array_column($calls, 0));
        self::assertNotContains('projects.destroyProject', \array_column($calls, 0));
    }

    public function test_destroy_removes_only_a_marked_service_and_then_its_empty_managed_project(): void
    {
        $calls = [];
        $appDeleted = $projectDeleted = false;
        $client = new EasyPanelClient(
            'https://panel.example.com',
            'token',
            transport: static function (string $procedure, array $input) use (&$calls, &$appDeleted, &$projectDeleted): mixed {
                $calls[] = [$procedure, $input];
                if ($procedure === 'services.app.destroyService') $appDeleted = true;
                if ($procedure === 'projects.destroyProject') $projectDeleted = true;
                if ($procedure === 'projects.listProjectsAndServices') {

                    return [
                        'projects' => $projectDeleted ? [] : [['name' => 'shippercli-demo-provider-v1-811454f76c57a1580028']],
                        'services' => !$appDeleted ? [[
                            'projectName' => 'shippercli-demo-provider-v1-811454f76c57a1580028',
                            'name' => 'web',
                            'type' => 'app',
                        ]] : [],
                    ];
                }

                if ($procedure === 'services.app.inspectService') {
                    return ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=shippercli-demo-provider-v1-811454f76c57a1580028"];
                }

                return null;
            },
        );
        $provider = new EasyPanelProvider($this->config(), $client);

        self::assertTrue($provider->destroy($this->project(), $this->profile()));
        self::assertContains('services.app.destroyService', \array_column($calls, 0));
        self::assertContains('projects.destroyProject', \array_column($calls, 0));
    }

    public function test_validation_requires_credentials_and_a_source(): void
    {
        $provider = new EasyPanelProvider();

        $errors = $provider->validate($this->project(), $this->profile());

        self::assertNotEmpty($errors);
        self::assertStringContainsString('URL', \implode(' ', $errors));
        self::assertStringContainsString('auth token', \implode(' ', $errors));
        self::assertStringContainsString('source', \implode(' ', $errors));
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return [
            'url' => 'https://panel.example.com',
            'auth_token' => 'token',
            'managed_prefix' => 'shippercli-demo-',
            'service_name' => 'web',
            'source' => [
                'type' => 'image',
                'image' => 'nginx:alpine',
            ],
        ];
    }

    private function project(): object
    {
        return new class {
            public function name(): string
            {
                return 'provider';
            }

            /** @return array<string, string> */
            public function repository(): array
            {
                return [];
            }
        };
    }

    private function profile(?string $domain = 'demo.shippercli.com'): object
    {
        return new class($domain) {
            public function __construct(private readonly ?string $domain) {}

            public function name(): string
            {
                return 'v1';
            }

            public function branch(): string
            {
                return 'main';
            }

            public function get(string $key): mixed
            {
                return match ($key) {
                    'domain' => $this->domain,
                    'env' => ['APP_ENV' => 'production'],
                    default => null,
                };
            }
        };
    }

    public function testPlanChecksOwnershipWithoutWrites(): void
    {
        $name = 'shipper-api-staging-'.substr(hash('sha256', json_encode(['api', 'staging'], JSON_THROW_ON_ERROR)), 0, 20);
        foreach (['new', 'owned', 'unowned', 'wrong-type', 'malformed', 'legacy', 'error'] as $mode) {
            $calls = [];
            $client = new EasyPanelClient('https://panel.example.com', 'token', transport: static function (string $procedure, array $input) use (&$calls, $mode, $name): array {
                $calls[] = $procedure;
                if ($mode === 'error') throw new \RuntimeException('sensitive API error');
                if ($procedure === 'projects.listProjectsAndServices') {
                    return [
                        'projects' => [['name' => $mode === 'legacy' ? 'shipper-api-staging' : $name]],
                        'services' => in_array($mode, ['new', 'legacy'], true) ? [] : [[
                            'projectName' => $name, 'name' => 'app', 'type' => $mode === 'wrong-type' ? 'mysql' : 'app',
                        ]],
                    ];
                }
                return ['env' => match ($mode) {
                    'owned' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT={$name}",
                    'malformed' => 'SHIPPERCLI_MANAGED="unterminated',
                    default => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=another-project",
                }];
            });
            $provider = new EasyPanelProvider([
                'url' => 'https://panel.example.com', 'auth_token' => 'token',
                'source' => ['type' => 'image', 'image' => 'nginx:alpine'],
            ], $client);
            $project = new class { public function name(): string { return 'api'; } };
            $profile = new class { public function name(): string { return 'staging'; } };
            $plan = $provider->plan($project, $profile);
            self::assertSame(! in_array($mode, ['new', 'owned'], true), $plan['blocked'], $mode);
            foreach ($calls as $call) self::assertContains($call, ['projects.listProjectsAndServices', 'services.app.inspectService']);
            if ($plan['blocked']) {
                self::assertCount(1, $plan['actions']);
                self::assertStringStartsWith('BLOCKED:', $plan['actions'][0]);
                self::assertStringNotContainsString('sensitive API error', $plan['actions'][0]);
            }
        }
    }

    public function testPlanBlocksDatabaseAndWorkerCollisionsBeforeAnyMutation(): void
    {
        foreach (['database-wrong-type', 'database-unowned', 'worker-wrong-type', 'worker-unowned'] as $mode) {
            $projectName = 'shipper-api-staging-'.substr(hash('sha256', json_encode(['api', 'staging'], JSON_THROW_ON_ERROR)), 0, 20);
            $calls = [];
            $service = match ($mode) {
                'database-wrong-type', 'database-unowned' => ['projectName' => $projectName, 'name' => 'db-main', 'type' => $mode === 'database-wrong-type' ? 'postgres' : 'mysql'],
                default => ['projectName' => $projectName, 'name' => 'worker-main', 'type' => $mode === 'worker-wrong-type' ? 'mysql' : 'app'],
            };
            $client = new EasyPanelClient('https://panel.example.com', 'token', transport: static function (string $procedure, array $input) use (&$calls, $mode, $projectName, $service): array {
                $calls[] = $procedure;
                if ($procedure === 'projects.listProjectsAndServices') {
                    return ['projects' => [['name' => $projectName]], 'services' => [$service]];
                }
                return match ($procedure) {
                    'services.mysql.inspectService' => ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=someone-else"],
                    'services.app.inspectService' => ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT=someone-else"],
                    default => throw new \LogicException('Plan must not mutate services.'),
                };
            });
            $project = new class($mode) {
                public function __construct(private string $mode) {}
                public function name(): string { return 'api'; }
                public function databases(): array
                {
                    return str_starts_with($this->mode, 'database-') ? [new class {
                        public function name(): string { return 'main'; }
                        public function user(): string { return 'main'; }
                        public function type(): string { return 'mysql'; }
                    }] : [];
                }
                public function queues(): array
                {
                    return str_starts_with($this->mode, 'worker-') ? ['main' => new class {
                        public function enabled(): bool { return true; }
                    }] : [];
                }
            };
            $provider = new EasyPanelProvider([
                'url' => 'https://panel.example.com', 'auth_token' => 'token',
                'source' => ['type' => 'image', 'image' => 'nginx:alpine'],
            ], $client);

            $plan = $provider->plan($project, new class { public function name(): string { return 'staging'; } });

            self::assertTrue($plan['blocked'], $mode);
            self::assertCount(1, $plan['actions']);
            self::assertStringStartsWith('BLOCKED:', $plan['actions'][0]);
            self::assertNotContains('projects.createProject', $calls);
            self::assertNotContains('createAppService', $calls);
            self::assertNotContains('services.mysql.createService', $calls);
            self::assertNotContains('services.app.updateEnv', $calls);
        }
    }

    public function testPlanBlocksLegacyDatabaseBeforeAnyMutation(): void
    {
        $projectName = 'shipper-api-staging-'.substr(hash('sha256', json_encode(['api', 'staging'], JSON_THROW_ON_ERROR)), 0, 20);
        $calls = [];
        $client = new EasyPanelClient('https://panel.example.com', 'token', transport: static function (string $procedure, array $input) use (&$calls, $projectName): array {
            $calls[] = $procedure;
            if ($procedure === 'projects.listProjectsAndServices') return ['projects' => [['name' => $projectName]], 'services' => [
                ['projectName' => $projectName, 'name' => 'db-main', 'type' => 'mysql'],
            ]];
            return ['env' => "SHIPPERCLI_MANAGED=1\nSHIPPERCLI_MANAGED_PROJECT={$projectName}"];
        });
        $project = new class {
            public function name(): string { return 'api'; }
            public function databases(): array { return [new class {
                public function name(): string { return 'main'; }
                public function user(): string { return 'main'; }
                public function type(): string { return 'mysql'; }
            }]; }
        };
        $provider = new EasyPanelProvider([
            'url' => 'https://panel.example.com', 'auth_token' => 'token',
            'source' => ['type' => 'image', 'image' => 'nginx:alpine'],
        ], $client);
        $profile = new class { public function name(): string { return 'staging'; } };
        $plan = $provider->plan($project, $profile);
        self::assertTrue($plan['blocked']);
        self::assertStringContainsString('cannot safely adopt', $plan['actions'][0]);
        self::assertNotContains('services.mysql.createService', $calls);
        self::assertNotContains('services.app.updateEnv', $calls);
    }

    public function testStatusDoesNotExposeInspectionSecretsOrInventDeploymentSuccess(): void
    {
        $project = new class { public function name(): string { return 'fixture'; } };
        $profile = new class { public function name(): string { return 'production'; } };
        $name = (new \ReflectionMethod(EasyPanelProvider::class, 'managedProjectName'))->invoke(new EasyPanelProvider, $project, $profile);
        foreach ([['running', 'running'], [null, 'unknown'], [false, 'unknown'], ['   ', 'unknown']] as [$state, $expected]) {
            $client = new EasyPanelClient('https://panel.example.test', 'synthetic-token', transport: static function (string $procedure) use ($name, $state): mixed {
                return match ($procedure) {
                    'projects.listProjectsAndServices' => ['projects' => [['name' => $name]], 'services' => [['projectName' => $name, 'name' => 'app', 'type' => 'app']]],
                    'services.app.inspectService' => ['status' => $state, 'env' => 'DB_PASSWORD=synthetic-secret', 'source' => ['token' => 'synthetic-secret'], 'image' => 'user:synthetic-secret@registry.example/app'],
                    default => throw new \RuntimeException('Unexpected status API call'),
                };
            });
            $result = (new EasyPanelProvider([], $client))->status($project, $profile);
            self::assertSame($expected, $result['state']);
            self::assertStringNotContainsString('synthetic-secret', json_encode($result, JSON_THROW_ON_ERROR));
            self::assertSame(['provider', 'state', 'project', 'service'], array_keys($result));
        }
    }
}
