<?php

declare(strict_types=1);

namespace ShipperCli\ProviderEasyPanel;

use ShipperCli\Contracts\DeploymentProviderInterface;
use ShipperCli\Contracts\DeploymentLogsProviderInterface;
use ShipperCli\Contracts\DeploymentStatusProviderInterface;
use ShipperCli\Contracts\ProviderCapabilitiesInterface;

final class EasyPanelProvider implements DeploymentLogsProviderInterface, DeploymentProviderInterface, DeploymentStatusProviderInterface, ProviderCapabilitiesInterface
{
    private const MANAGED_MARKER = 'SHIPPERCLI_MANAGED=1';

    private const PREVIEW_DOMAIN_ERROR = 'EasyPanel preview requires a concrete hostname.';

    /** @var array<string, mixed> */
    private readonly array $config;

    private ?EasyPanelClient $client;

    private string $lastError = '';

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [], ?EasyPanelClient $client = null)
    {
        $this->config = $config;
        $this->client = $client;
    }

    public function getName(): string
    {
        return 'easypanel';
    }

    public function capabilities(): array
    {
        return [
            'app_deploy' => ['state' => 'supported'],
            'domain_management' => ['state' => 'supported'],
            'ssl' => ['state' => 'supported', 'limitations' => ['Certificate issuance and renewal are delegated to EasyPanel; Shipper manages the HTTPS domain binding rather than certificate resources.']],
            'env' => ['state' => 'supported'],
            'databases' => ['state' => 'supported'],
            'profiles' => ['state' => 'supported'],
            'background_workloads' => ['state' => 'partial', 'limitations' => ['Queue workers use managed app services; scheduled jobs use a managed Box service and require a Git or GitHub source. Daemon/process supervision is not implemented.']],
            'observability' => ['state' => 'partial', 'limitations' => ['Service logs require EasyPanel log aggregation to be enabled.']],
            'rollback' => ['state' => 'unsupported'],
            'previews' => ['state' => 'partial', 'limitations' => ['Owned preview services can be enumerated and removed through the core orphan-cleanup flow; EasyPanel domain cleanup remains provider API dependent.']],
            'server_lifecycle' => ['state' => 'unsupported'],
        ];
    }

    public function validate(object $project, object $profile): array
    {
        $errors = $this->validateConnectionConfig();
        try {
            $this->databaseEnvironmentPrefixes($project);
            $this->assertUniqueWorkloadNames($project);
            $applicationEnvironment = $this->environment('validation', $profile, [], '', $project);
            $this->databaseApplicationEnvironment($project, $applicationEnvironment);
        } catch (\InvalidArgumentException $exception) {
            $errors[] = $exception->getMessage();
        }
        $source = $this->source($project, $profile);

        if ($source === null) {
            $errors[] = 'EasyPanel source is required. Configure an image, Git repository, GitHub repository, or Dockerfile.';
        } else {
            $errors = [...$errors, ...$this->validateSource($source)];
        }

        if (method_exists($project, 'cron') && $project->cron() !== []
            && ! in_array($source['type'] ?? null, ['git', 'github'], true)) {
            $errors[] = 'EasyPanel cron requires a Git or GitHub source so the scheduler Box service can run the application code.';
        }

        $domain = $this->profileValue($profile, 'domain');
        if ($this->profileName($profile) === 'preview' && $this->normalizeDomain($domain) === null) {
            $errors[] = self::PREVIEW_DOMAIN_ERROR;
        } elseif ($domain !== null && $domain !== '' && $this->normalizeDomain($domain) === null) {
            $errors[] = 'EasyPanel profile domain must be a valid hostname or URL.';
        }

        return $errors;
    }

    public function plan(object $project, object $profile): array
    {
        $projectName = $this->managedProjectName($project, $profile);
        $serviceName = $this->serviceName();
        $source = $this->source($project, $profile) ?? ['type' => 'unknown'];
        $domain = $this->normalizeDomain($this->profileValue($profile, 'domain'));
        $blocked = null;
        $workloadActions = [];
        $errors = $this->validate($project, $profile);
        if ($errors !== []) {
            $blocked = implode(' ', $errors);
        } else {
            try {
                $client = $this->getClient();
                $inventory = $client->listProjectsAndServices();
                $existingEnvironment = '';
                if ($this->hasLegacyTarget($inventory, $project, $profile)) {
                    $blocked = 'A legacy EasyPanel project requires explicit ownership review and migration.';
                } else {
                    $service = $this->findService($inventory, $projectName, $serviceName);
                    if ($service !== null) {
                        if (($service['type'] ?? null) !== 'app') {
                            $blocked = 'The EasyPanel app service name is occupied by another service type.';
                        } else {
                            $details = $client->inspectAppService($projectName, $serviceName);
                            $env = is_string($details['env'] ?? null) ? $details['env'] : '';
                            if (! $this->hasEnvironmentLine($env, self::MANAGED_MARKER)
                                || ! $this->hasEnvironmentLine($env, 'SHIPPERCLI_MANAGED_PROJECT='.$projectName)) {
                                $blocked = 'Existing EasyPanel service lacks matching project/profile ownership markers.';
                            } else {
                                $existingEnvironment = $env;
                            }
                        }
                    }
                    if ($blocked === null) {
                        $applicationEnvironment = $this->environment($projectName, $profile, [], $existingEnvironment, $project);
                        $blocked = $this->planDatabaseAndWorkloadPrerequisites(
                            $client, $project, $projectName, $inventory, $applicationEnvironment,
                        );
                    }
                    if ($blocked === null) {
                        $workloadActions = $this->workloadActions($client, $project, $projectName, $inventory);
                    }
                }
            } catch (\Throwable) {
                $blocked = 'Unable to verify EasyPanel ownership. Check API access before planning changes.';
            }
        }
        $actions = [
            'Create or reuse managed EasyPanel project: '.$projectName,
            'Create or reuse app service: '.$serviceName,
            'Configure '.$this->sourceDescription($source),
            'Apply environment variables and Shipper ownership marker',
        ];

        $actions = [...$actions, ...$workloadActions];

        if ($domain !== null) {
            $actions[] = 'Create or reuse HTTPS domain: '.$domain;
        } elseif ($this->booleanConfig('automatic_domain', true)) {
            $actions[] = 'Create an HTTPS domain from EasyPanel settings if the app has no domain';
        }

        $actions[] = 'Deploy app service through the EasyPanel API';

        return [
            'provider' => $this->getName(),
            'project' => $this->projectName($project),
            'profile' => $this->profileName($profile),
            'easypanel_project' => $projectName,
            'service' => $serviceName,
            'source_type' => $source['type'] ?? 'unknown',
            'domain' => $domain,
            'blocked' => $blocked !== null,
            'actions' => $blocked === null ? $actions : ['BLOCKED: '.$blocked],
            'note' => $blocked === null
                ? 'Database and workload prerequisites are rechecked during apply.'
                : 'No deployment actions are authorized by this plan.',
        ];
    }

    /** @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory */
    private function planDatabaseAndWorkloadPrerequisites(
        EasyPanelClient $client,
        object $project,
        string $projectName,
        array $inventory,
        string $applicationEnvironment,
    ): ?string {
        $prefixes = $this->databaseEnvironmentPrefixes($project);
        $available = $this->databaseApplicationEnvironment($project, $applicationEnvironment);
        $databases = $this->sectionDeclared($project, 'databases', 'databases') && method_exists($project, 'databases')
            ? $project->databases() : [];
        foreach ($databases as $database) {
            $type = $this->databaseType($database);
            $serviceName = $this->databaseServiceName($database->name());
            $service = $this->findService($inventory, $projectName, $serviceName);
            if ($service === null) {
                continue;
            }
            if (($service['type'] ?? null) !== $type) {
                return "EasyPanel database service {$serviceName} already exists with a different type.";
            }
            $details = $client->inspectDatabaseService($type, $projectName, $serviceName);
            $env = is_string($details['env'] ?? null) ? $details['env'] : '';
            // EasyPanel exposes no database environment update operation. A marker
            // supplied at create time cannot distinguish resources after creation
            // unless it matches the exact declaration scope and is a created marker.
            if (! $this->databaseCreatedMarkerMatches($env, $projectName, $serviceName)) {
                return "Existing EasyPanel database {$serviceName} lacks a matching Shipper-created ownership marker; this EasyPanel API cannot safely adopt it.";
            }
            $prefix = $prefixes[$database->name()];
            $databaseName = $this->databaseIdentifier($database->name());
            $username = $this->databaseUsername($database, $type);
            if (($available[$prefix.'_DATABASE'] ?? null) !== $databaseName
                || ! $this->databaseUsernameMatches($available[$prefix.'_USERNAME'] ?? null, $username, $type)
                || ! is_string($available[$prefix.'_HOST'] ?? null) || $available[$prefix.'_HOST'] === ''
                || ! is_string($available[$prefix.'_PASSWORD'] ?? null) || $available[$prefix.'_PASSWORD'] === '') {
                return "Existing EasyPanel database {$serviceName} requires matching {$prefix} connection settings and a password in the application environment.";
            }
        }

        $queues = $this->sectionDeclared($project, 'queues', 'queues') && method_exists($project, 'queues')
            ? $project->queues() : [];
        foreach ($queues as $name => $queue) {
            if (method_exists($queue, 'enabled') && ! $queue->enabled()) {
                continue;
            }
            $workerName = 'worker-'.$this->slug((string) $name);
            $service = $this->findService($inventory, $projectName, $workerName);
            if ($service === null) {
                continue;
            }
            if (($service['type'] ?? null) !== 'app') {
                return "EasyPanel worker service {$workerName} is not an app service.";
            }
            $details = $client->inspectAppService($projectName, $workerName);
            try {
                $this->ownedWorkloadEnvironment($details, $projectName, 'WORKER', $workerName);
            } catch (\RuntimeException) {
                return "Existing EasyPanel worker {$workerName} lacks matching project ownership markers.";
            }
        }

        $crons = $this->sectionDeclared($project, 'cron', 'cron') && method_exists($project, 'cron')
            ? $project->cron() : [];
        $scheduler = $this->findService($inventory, $projectName, 'scheduler');
        // Apply updates this service, or deletes it when no cron jobs are declared.
        if ($scheduler !== null) {
            if (($scheduler['type'] ?? null) !== 'box') {
                return 'EasyPanel scheduler service name is already used by a non-Box service.';
            }
            $details = $client->inspectBoxService($projectName, 'scheduler');
            try {
                $this->ownedWorkloadEnvironment($details, $projectName, 'CRON', 'scheduler');
            } catch (\RuntimeException) {
                return 'Existing EasyPanel scheduler lacks matching project ownership markers.';
            }
        }

        return null;
    }

    /**
     * @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory
     * @return list<string>
     */
    private function workloadActions(EasyPanelClient $client, object $project, string $projectName, array $inventory): array
    {
        $actions = [];
        $databases = $this->sectionDeclared($project, 'databases', 'databases') && method_exists($project, 'databases')
            ? $project->databases() : [];
        foreach ($databases as $database) {
            if (method_exists($database, 'name')) {
                $actions[] = 'Create or reuse '.$this->databaseType($database).' database service: '.$this->databaseServiceName($database->name());
            }
        }
        $workers = $this->desiredWorkers($project);
        foreach (array_keys($workers) as $workerName) {
            $actions[] = 'Create or update queue worker service: '.$workerName;
        }
        $crons = $this->sectionDeclared($project, 'cron', 'cron') && method_exists($project, 'cron')
            ? $project->cron() : [];
        if ($crons !== []) {
            $actions[] = 'Create or update the scheduler service for declared cron jobs';
        }
        foreach ($this->undeclaredWorkers($client, $inventory, $projectName, $workers) as $workerName) {
            $actions[] = 'Delete owned worker service, no longer declared: '.$workerName;
        }
        if ($crons === [] && $this->findService($inventory, $projectName, 'scheduler') !== null) {
            $actions[] = 'Delete owned scheduler service: no cron jobs are declared';
        }
        $reconcile = $this->booleanConfig('reconcile_databases', false);
        foreach (array_keys($this->undeclaredDatabases($client, $project, $projectName, $inventory)) as $serviceName) {
            $actions[] = $reconcile
                ? 'Delete database and its data, no longer declared: '.$serviceName
                : 'Keep database, no longer declared: '.$serviceName.' (set reconcile_databases: true to delete it)';
        }

        return $actions;
    }

    public function apply(object $project, object $profile): bool
    {
        $this->lastError = '';
        $errors = $this->validate($project, $profile);
        if ($errors !== []) {
            $this->lastError = \implode("\n", $errors);

            return false;
        }

        $projectName = $this->managedProjectName($project, $profile);
        $serviceName = $this->serviceName();

        try {
            $client = $this->getClient();
            $inventory = $client->listProjectsAndServices();

            if ($this->hasLegacyTarget($inventory, $project, $profile)) {
                throw new \RuntimeException('Refusing to apply while a legacy EasyPanel project exists under the ambiguous name. Review its exact project/profile ownership and migrate it explicitly.');
            }

            $projectExists = $this->projectExists($inventory, $projectName);
            $service = $this->findService($inventory, $projectName, $serviceName);
            $existingEnvironment = '';
            if ($service !== null && ($service['type'] ?? null) !== 'app') {
                throw new \RuntimeException('The managed EasyPanel service name is already used by a non-app service.');
            }

            if ($service !== null) {
                $inspected = $client->inspectAppService($projectName, $serviceName);
                $env = \is_string($inspected['env'] ?? null) ? $inspected['env'] : '';
                $existingEnvironment = $env;
                if (! $this->hasEnvironmentLine($env, self::MANAGED_MARKER)
                    || ! $this->hasEnvironmentLine($env, 'SHIPPERCLI_MANAGED_PROJECT='.$projectName)) {
                    throw new \RuntimeException('Refusing to modify an EasyPanel service without Shipper ownership markers.');
                }
            }

            $prerequisiteError = $this->planDatabaseAndWorkloadPrerequisites(
                $client,
                $project,
                $projectName,
                $inventory,
                $this->environment($projectName, $profile, [], $existingEnvironment, $project),
            );
            if ($prerequisiteError !== null) {
                throw new \RuntimeException($prerequisiteError);
            }

            if (! $projectExists) {
                $client->createProject($projectName);
            }

            if ($service === null) {
                $client->createAppService($projectName, $serviceName, self::MANAGED_MARKER."\nSHIPPERCLI_MANAGED_PROJECT={$projectName}");
                $inspection = $client->inspectAppService($projectName, $serviceName);
                $existingEnvironment = \is_string($inspection['env'] ?? null) ? $inspection['env'] : '';
                if (! $this->hasEnvironmentLine($existingEnvironment, self::MANAGED_MARKER)
                    || ! $this->hasEnvironmentLine($existingEnvironment, 'SHIPPERCLI_MANAGED_PROJECT='.$projectName)) {
                    throw new \RuntimeException('EasyPanel did not persist Shipper ownership markers at app creation.');
                }
            }

            $databaseEnvironment = $this->applyDatabases(
                $client, $project, $projectName,
                $this->environment($projectName, $profile, [], $existingEnvironment, $project),
                function (array $connection) use ($client, $project, $profile, $projectName, $serviceName, &$existingEnvironment): void {
                    try {
                        $client->updateEnvironment($projectName, $serviceName, $this->environment($projectName, $profile, $connection, $existingEnvironment, $project));
                        $inspection = $client->inspectAppService($projectName, $serviceName);
                        if (! \is_string($inspection['env'] ?? null)) {
                            throw new \RuntimeException('Missing environment');
                        }
                        $saved = $this->databaseApplicationEnvironment($project, $inspection['env']);
                        foreach ($connection as $key => $value) {
                            if (($saved[$key] ?? null) !== $value) {
                                throw new \RuntimeException('Connection mismatch');
                            }
                        }
                        $existingEnvironment = $inspection['env'];
                    } catch (\Throwable) {
                        throw new \RuntimeException('EasyPanel database connection environment could not be verified; review the created database before retrying.');
                    }
                },
            );

            $source = $this->source($project, $profile);
            \assert($source !== null);
            $this->configureSource($client, $projectName, $serviceName, $source, $profile);
            $finalEnvironment = $this->environment($projectName, $profile, $databaseEnvironment, $existingEnvironment, $project);
            $this->writeVerifiedEnvironment($client, $project, $projectName, $serviceName, $finalEnvironment);
            $this->applyWorkers($client, $project, $profile, $projectName, $source, $databaseEnvironment);
            $this->applyCron($client, $project, $profile, $projectName, $source, $databaseEnvironment);

            $domain = $this->normalizeDomain($this->profileValue($profile, 'domain'));
            $this->reconcileAppDomain($client, $projectName, $serviceName, $domain);

            $client->deployAppService($projectName, $serviceName);

            return true;
        } catch (\Throwable $exception) {
            $this->lastError = 'EasyPanel deployment failed: '.$exception->getMessage();

            return false;
        }
    }

    public function destroy(object $project, object $profile): bool
    {
        $domain = $this->profileValue($profile, 'domain');
        if ($this->profileName($profile) === 'preview' && $this->normalizeDomain($domain) === null) {
            $this->lastError = self::PREVIEW_DOMAIN_ERROR;

            return false;
        }

        return $this->destroyTarget($project, $profile, $this->managedProjectName($project, $profile));
    }

    private function destroyTarget(object $project, object $profile, string $projectName, bool $removeUndeclaredDatabases = false): bool
    {
        $this->lastError = '';
        $errors = $this->validateConnectionConfig();
        if ($errors !== []) {
            $this->lastError = \implode("\n", $errors);

            return false;
        }

        $serviceName = $this->serviceName();
        $managedPrefix = $this->managedPrefix();

        if (! \str_starts_with($projectName, $managedPrefix)) {
            $this->lastError = 'Refusing to destroy an EasyPanel project outside the configured managed prefix.';

            return false;
        }

        try {
            $client = $this->getClient();
            $inventory = $client->listProjectsAndServices();
            if (! $this->projectExists($inventory, $projectName)) {
                if ($this->hasLegacyTarget($inventory, $project, $profile)) {
                    throw new \RuntimeException('Refusing to destroy a legacy EasyPanel project without unambiguous project/profile scope. Review and migrate it explicitly.');
                }
                return true;
            }

            $service = $this->findService($inventory, $projectName, $serviceName);
            if ($service === null) {
                if ($this->booleanConfig('destroy_project', true) && ! $this->projectHasServices($inventory, $projectName)) {
                    throw new \RuntimeException('The empty EasyPanel project is still present and has no app ownership markers. Verify its ownership and remove it in EasyPanel if appropriate.');
                }
                return true;
            }

            if (($service['type'] ?? null) !== 'app') {
                throw new \RuntimeException('Refusing to destroy a non-app EasyPanel service.');
            }

            $inspected = $client->inspectAppService($projectName, $serviceName);
            $env = \is_string($inspected['env'] ?? null) ? $inspected['env'] : '';
            $ownershipMarker = 'SHIPPERCLI_MANAGED_PROJECT='.$projectName;
            if (! $this->hasEnvironmentLine($env, self::MANAGED_MARKER) || ! $this->hasEnvironmentLine($env, $ownershipMarker)) {
                throw new \RuntimeException('Refusing to destroy an EasyPanel service without Shipper ownership markers.');
            }

            $this->destroyWorkers($client, $project, $projectName);
            $this->destroyCron($client, $project, $projectName);
            $created = $this->undeclaredDatabases($client, $project, $projectName, $inventory, true);
            if (! $removeUndeclaredDatabases && ! $this->booleanConfig('reconcile_databases', false)) {
                $created = \array_diff_key($created, $this->undeclaredDatabases($client, $project, $projectName, $inventory, false));
            }
            $this->destroyDatabases($client, $projectName, $created);
            $client->destroyAppService($projectName, $serviceName);

            $remaining = $client->listProjectsAndServices();
            if ($this->findService($remaining, $projectName, $serviceName) !== null) {
                throw new \RuntimeException('EasyPanel app deletion remains unconfirmed; the service is still visible. Recheck before retrying.');
            }
            if ($this->booleanConfig('destroy_project', true)) {
                if (! $this->projectHasServices($remaining, $projectName)) {
                    $deletionError = null;
                    try {
                        $client->destroyProject($projectName);
                    } catch (\RuntimeException $exception) {
                        // EasyPanel can delete the project even when its response cannot be decoded.
                        $deletionError = $exception;
                    }
                    $afterProject = $client->listProjectsAndServices();
                    if ($this->projectExists($afterProject, $projectName)) {
                        throw $deletionError ?? new \RuntimeException('EasyPanel project deletion remains unconfirmed; the project is still visible. Recheck before retrying.');
                    }
                }
            }

            return true;
        } catch (\Throwable $exception) {
            $this->lastError = 'EasyPanel cleanup failed: '.$exception->getMessage();

            return false;
        }
    }

    /** @return array<int, array{site_id: int, domain: string}> */
    public function listSites(object $project, object $profile): array
    {
        if ($this->profileName($profile) !== 'preview') {
            return [];
        }

        $client = $this->getClient();
        $serviceName = $this->serviceName();
        $prefix = $this->legacyManagedProjectName($project, $profile).'-';
        $sites = [];
        foreach ($client->listProjectsAndServices()['services'] as $service) {
            $projectName = $service['projectName'] ?? null;
            if (! is_string($projectName) || ! str_starts_with($projectName, $prefix)
                || ($service['name'] ?? null) !== $serviceName || ($service['type'] ?? null) !== 'app') {
                continue;
            }

            $inspected = $client->inspectAppService($projectName, $serviceName);
            $env = is_string($inspected['env'] ?? null) ? $inspected['env'] : '';
            if (! $this->hasEnvironmentLine($env, self::MANAGED_MARKER)
                || ! $this->hasEnvironmentLine($env, 'SHIPPERCLI_MANAGED_PROJECT='.$projectName)) {
                continue;
            }

            $domains = $client->listDomains($projectName, $serviceName);
            $hosts = array_unique(array_map(
                fn (array $binding): ?string => $this->normalizeDomain($binding['host'] ?? $binding['domain'] ?? null),
                $domains,
            ));
            if (count($hosts) !== 1) {
                continue;
            }
            $host = $hosts[0];
            if ($host !== null && $projectName === $this->scopedProjectName($project, $profile, $host)) {
                $sites[] = ['site_id' => $this->previewSiteId($projectName, $serviceName), 'domain' => $host];
            }
        }

        return $sites;
    }

    public function deleteSiteWithDatabases(object $project, object $profile, int $siteId): bool
    {
        $matches = array_values(array_filter(
            $this->listSites($project, $profile),
            static fn (array $site): bool => $site['site_id'] === $siteId,
        ));
        if (count($matches) !== 1) {
            $this->lastError = 'Refusing to destroy an EasyPanel preview target without a unique owned site ID.';

            return false;
        }

        return $this->destroyTarget($project, $profile, $this->scopedProjectName($project, $profile, $matches[0]['domain']), removeUndeclaredDatabases: true);
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    private function writeVerifiedEnvironment(EasyPanelClient $client, object $project, string $projectName, string $serviceName, string $environment, string $type = 'app'): void
    {
        try {
            $expected = $this->databaseApplicationEnvironment($project, $environment);
            if ($type === 'box') {
                $client->updateBoxEnvironment($projectName, $serviceName, $environment);
                $inspection = $client->inspectBoxService($projectName, $serviceName);
            } else {
                $client->updateEnvironment($projectName, $serviceName, $environment);
                $inspection = $client->inspectAppService($projectName, $serviceName);
            }
            $content = $inspection['env'] ?? null;
            if ($type === 'box' && \is_array($content)) {
                $content = $content['content'] ?? null;
            }
            if (! \is_string($content)) {
                throw new \RuntimeException('Missing environment');
            }
            $saved = $this->databaseApplicationEnvironment($project, $content);
            foreach ($expected as $key => $value) {
                if (($saved[$key] ?? null) !== $value) {
                    throw new \RuntimeException('Environment mismatch');
                }
            }
        } catch (\Throwable) {
            $label = $type === 'box' ? 'scheduler' : 'application';
            throw new \RuntimeException("EasyPanel {$label} environment could not be verified.");
        }
    }

    /** @return array<string, string> */
    /** @return array<string, mixed> */
    private function databaseApplicationEnvironment(object $project, string $environment): array
    {
        try {
            // phpdotenv can silently discard an unfinished multiline value at EOF.
            $probe = '__SHIPPER_ENV_END_'.\bin2hex(\random_bytes(16));
            $available = \Dotenv\Dotenv::parse($environment."\n".$probe."=1\n");
            if (($available[$probe] ?? null) !== '1') {
                throw new \InvalidArgumentException('Incomplete environment input');
            }
            unset($available[$probe]);
        } catch (\Throwable) {
            throw new \InvalidArgumentException('Cannot parse the EasyPanel database application environment.');
        }
        foreach ($this->databaseEnvironmentPrefixes($project) as $prefix) {
            $key = $prefix.'_PASSWORD';
            if (\array_key_exists($key, $available) && (! \is_string($available[$key]) || $available[$key] === '')) {
                throw new \InvalidArgumentException('Explicit EasyPanel database passwords must be nonempty strings.');
            }
        }
        return $available;
    }

    private function applyDatabases(EasyPanelClient $client, object $project, string $projectName, string $applicationEnvironment = '', ?callable $persistConnection = null): array
    {
        $environment = [];
        $databases = $this->sectionDeclared($project, 'databases', 'databases') && method_exists($project, 'databases')
            ? $project->databases()
            : [];
        $prefixes = $this->databaseEnvironmentPrefixes($project);
        $available = $this->databaseApplicationEnvironment($project, $applicationEnvironment);
        foreach ($databases as $database) {
            if (! method_exists($database, 'name')) {
                continue;
            }
            $type = $this->databaseType($database);
            $serviceName = $this->databaseServiceName($database->name());
            $databaseName = $this->databaseIdentifier($database->name());
            $username = $this->databaseUsername($database, $type);
            $inventory = $client->listProjectsAndServices();
            $service = $this->findService($inventory, $projectName, $serviceName);
            if ($service !== null) {
                if (($service['type'] ?? null) !== $type) {
                    throw new \RuntimeException("EasyPanel database service {$serviceName} already exists with a different type.");
                }
                $inspected = $client->inspectDatabaseService($type, $projectName, $serviceName);
                $value = $inspected['env'] ?? '';
                if (\is_array($value)) $value = $value['content'] ?? '';
                $env = \is_string($value) ? $value : '';
                if (! $this->databaseCreatedMarkerMatches($env, $projectName, $serviceName)) {
                    throw new \RuntimeException("Refusing to reuse EasyPanel database {$serviceName} without a matching Shipper-created ownership marker. This EasyPanel API cannot safely adopt existing databases.");
                }
                $prefix = $prefixes[$database->name()];
                if (($available[$prefix.'_DATABASE'] ?? null) !== $databaseName
                    || ! $this->databaseUsernameMatches($available[$prefix.'_USERNAME'] ?? null, $username, $type)
                    || ! \is_string($available[$prefix.'_HOST'] ?? null) || $available[$prefix.'_HOST'] === ''
                    || ! \is_string($available[$prefix.'_PASSWORD'] ?? null) || $available[$prefix.'_PASSWORD'] === '') {
                    throw new \RuntimeException("Existing EasyPanel database {$serviceName} requires matching {$prefix} connection settings and a password in the application environment.");
                }
                if ($type === 'redis' && $available[$prefix.'_USERNAME'] !== $username) {
                    $environment = [...$environment,
                        $prefix.'_HOST' => $available[$prefix.'_HOST'],
                        $prefix.'_DATABASE' => $databaseName,
                        $prefix.'_USERNAME' => $username,
                        $prefix.'_PASSWORD' => $available[$prefix.'_PASSWORD'],
                    ];
                }
                continue;
            }

            $prefix = $prefixes[$database->name()];
            $password = $available[$prefix.'_PASSWORD'] ?? (string) ($this->config['database_password'] ?? bin2hex(random_bytes(16)));
            $payload = [
                'databaseName' => $databaseName,
                'user' => $username,
                'password' => $password,
                'rootPassword' => (string) ($this->config['database_root_password'] ?? bin2hex(random_bytes(20))),
                'env' => self::MANAGED_MARKER."\nSHIPPERCLI_MANAGED_PROJECT={$projectName}\nSHIPPERCLI_DATABASE_CREATED=".$this->databaseScopeHash($projectName, $serviceName),
            ];
            $client->createDatabaseService($type, $projectName, $serviceName, $payload);

            $prefix = $prefixes[$database->name()];
            $environment = [...$environment,
                $prefix.'_HOST' => $serviceName,
                $prefix.'_DATABASE' => $databaseName,
                $prefix.'_USERNAME' => $username,
                $prefix.'_PASSWORD' => $password,
            ];
            if ($persistConnection !== null) {
                $persistConnection($environment);
            }
        }

        if ($this->booleanConfig('reconcile_databases', false)) {
            $this->reconcileDatabases($client, $project, $projectName);
        }

        return $environment;
    }

    /** @param array<string, mixed> $source */
    /** @param array<string, string> $databaseEnvironment */
    private function applyWorkers(EasyPanelClient $client, object $project, object $profile, string $projectName, array $source, array $databaseEnvironment = []): void
    {
        $queues = $this->sectionDeclared($project, 'queues', 'queues') && method_exists($project, 'queues')
            ? $project->queues()
            : [];
        $inventory = $client->listProjectsAndServices();
        $this->reconcileWorkers($client, $inventory, $projectName, $this->desiredWorkers($project));

        foreach ($queues as $name => $queue) {
            if (method_exists($queue, 'enabled') && ! $queue->enabled()) {
                continue;
            }
            $workerName = 'worker-'.$this->slug((string) $name);
            $inventory = $client->listProjectsAndServices();
            $worker = $this->findService($inventory, $projectName, $workerName);
            if ($worker !== null && ($worker['type'] ?? null) !== 'app') {
                throw new \RuntimeException("EasyPanel worker service {$workerName} is not an app service.");
            }
            if ($worker === null) {
                $client->createAppService($projectName, $workerName, self::MANAGED_MARKER."\nSHIPPERCLI_MANAGED_PROJECT={$projectName}\nSHIPPERCLI_MANAGED_WORKER={$workerName}");
            }
            $inspected = $client->inspectAppService($projectName, $workerName);
            $existingEnvironment = $this->ownedWorkloadEnvironment($inspected, $projectName, 'WORKER', $workerName);

            $this->configureSource($client, $projectName, $workerName, $source, $profile);
            $this->writeVerifiedEnvironment($client, $project, $projectName, $workerName, $this->environment($projectName, $profile, $databaseEnvironment, $existingEnvironment, $project)."\nSHIPPERCLI_MANAGED_WORKER={$workerName}");
            $connection = method_exists($queue, 'connection') ? $queue->connection() : 'database';
            $queueName = method_exists($queue, 'queue') ? $queue->queue() : 'default';
            $command = "php artisan queue:work {$connection} --queue={$queueName}";
            if (method_exists($queue, 'sleep')) {
                $command .= ' --sleep='.$queue->sleep();
            }
            if (method_exists($queue, 'maxTries')) {
                $command .= ' --tries='.$queue->maxTries();
            }
            if (method_exists($queue, 'timeout')) {
                $command .= ' --timeout='.$queue->timeout();
            }
            $client->updateAppDeployment($projectName, $workerName, ['command' => $command]);
            $client->deployAppService($projectName, $workerName);
        }
    }

    private function destroyWorkers(EasyPanelClient $client, object $project, string $projectName): void
    {
        $inventory = $client->listProjectsAndServices();
        $this->reconcileWorkers($client, $inventory, $projectName, []);
    }

    /** @param array<string, mixed> $source */
    /** @param array<string, string> $databaseEnvironment */
    private function applyCron(EasyPanelClient $client, object $project, object $profile, string $projectName, array $source, array $databaseEnvironment = []): void
    {
        $crons = $this->sectionDeclared($project, 'cron', 'cron') && method_exists($project, 'cron')
            ? $project->cron()
            : [];

        $serviceName = 'scheduler';
        $inventory = $client->listProjectsAndServices();
        $service = $this->findService($inventory, $projectName, $serviceName);
        if ($crons === []) {
            if ($service !== null) {
                $this->destroyOwnedCronService($client, $projectName, $service);
            }

            return;
        }
        if ($service !== null && ($service['type'] ?? null) !== 'box') {
            throw new \RuntimeException('EasyPanel scheduler service name is already used by a non-Box service.');
        }
        $existingEnvironment = '';
        $initialize = $service === null;
        if ($service !== null) {
            $inspected = $client->inspectBoxService($projectName, $serviceName);
            $existingEnvironment = $this->ownedWorkloadEnvironment($inspected, $projectName, 'CRON', $serviceName);
            $initialize = ($inspected['codeInitialized'] ?? null) === false;
        }
        if ($service === null) {
            $client->createBoxService($projectName, $serviceName);
        }

        $this->writeVerifiedEnvironment(
            $client, $project, $projectName, $serviceName,
            $this->environment($projectName, $profile, $databaseEnvironment, $existingEnvironment, $project)."\nSHIPPERCLI_MANAGED_CRON={$serviceName}",
            'box',
        );
        if ($initialize) {
            $client->initializeBoxService($projectName, $serviceName);
        }
        $repository = $this->cronRepository($source);
        $client->cloneBoxRepository(
            $projectName,
            $serviceName,
            $repository,
            $this->profileBranch($profile),
            $this->privateRepository($source),
        );

        $scripts = [];
        foreach ($crons as $name => $cron) {
            if (method_exists($cron, 'enabled') && ! $cron->enabled()) {
                continue;
            }
            $scripts[] = [
                'name' => $this->slug((string) $name),
                'content' => method_exists($cron, 'command') ? $cron->command() : '',
                'schedule' => $this->cronSchedule(method_exists($cron, 'frequency') ? $cron->frequency() : 'daily'),
                'enabled' => true,
                'webhookToken' => $this->cronWebhookToken($projectName, (string) $name),
            ];
        }
        try {
            $client->updateBoxScripts($projectName, $serviceName, $scripts);
        } catch (\RuntimeException $exception) {
            throw new \RuntimeException('EasyPanel scheduler script update failed: '.$exception->getMessage(), 0, $exception);
        }
        try {
            $client->restartBoxService($projectName, $serviceName);
        } catch (\RuntimeException $exception) {
            throw new \RuntimeException('EasyPanel scheduler restart failed: '.$exception->getMessage(), 0, $exception);
        }
    }

    private function cronSchedule(string $frequency): string
    {
        $frequency = trim($frequency);
        if ($frequency === '') {
            throw new \RuntimeException('EasyPanel cron frequency must be a cron expression or a supported alias.');
        }

        if (preg_match('/^\S+\s+\S+\s+\S+\s+\S+\s+\S+$/', $frequency) === 1) {
            return $frequency;
        }

        return match (strtolower($frequency)) {
            'every_minute', 'every-minute', 'minutely' => '* * * * *',
            'hourly' => '0 * * * *',
            'daily' => '0 0 * * *',
            'weekly' => '0 0 * * 0',
            'monthly' => '0 0 1 * *',
            'yearly', 'annually' => '0 0 1 1 *',
            default => throw new \RuntimeException("Unsupported EasyPanel cron frequency: {$frequency}. Use a five-field cron expression."),
        };
    }

    /** @param array<string, mixed> $source */
    private function cronRepository(array $source): string
    {
        if (($source['type'] ?? null) === 'git') {
            return (string) $source['repo'];
        }
        return 'https://github.com/'.(string) $source['owner'].'/'.(string) $source['repo'].'.git';
    }

    private function destroyCron(EasyPanelClient $client, object $project, string $projectName): void
    {
        $inventory = $client->listProjectsAndServices();
        $service = $this->findService($inventory, $projectName, 'scheduler');
        if ($service === null) {
            return;
        }
        $this->destroyOwnedCronService($client, $projectName, $service);
    }

    /** @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory @param array<string, bool> $desired */
    private function reconcileWorkers(EasyPanelClient $client, array $inventory, string $projectName, array $desired): void
    {
        foreach ($this->undeclaredWorkers($client, $inventory, $projectName, $desired) as $workerName) {
            $client->destroyAppService($projectName, $workerName);
            $this->assertServiceAbsent($client, $projectName, $workerName);
        }
    }

    /** @return array<string, true> */
    private function desiredWorkers(object $project): array
    {
        $queues = $this->sectionDeclared($project, 'queues', 'queues') && method_exists($project, 'queues')
            ? $project->queues()
            : [];
        $desired = [];
        foreach ($queues as $name => $queue) {
            if (! method_exists($queue, 'enabled') || $queue->enabled()) {
                $desired['worker-'.$this->slug((string) $name)] = true;
            }
        }

        return $desired;
    }

    /**
     * Owned worker services that apply and destroy delete.
     *
     * @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory
     * @param array<string, bool> $desired
     * @return list<string>
     */
    private function undeclaredWorkers(EasyPanelClient $client, array $inventory, string $projectName, array $desired): array
    {
        $undeclared = [];
        foreach ($inventory['services'] as $service) {
            $workerName = (string) ($service['name'] ?? '');
            if (($service['projectName'] ?? null) !== $projectName || ($service['type'] ?? null) !== 'app'
                || ! str_starts_with($workerName, 'worker-') || isset($desired[$workerName])) {
                continue;
            }
            $inspected = $client->inspectAppService($projectName, $workerName);
            $env = is_string($inspected['env'] ?? null) ? $inspected['env'] : '';
            if ($this->hasEnvironmentLine($env, self::MANAGED_MARKER)
                && $this->hasEnvironmentLine($env, 'SHIPPERCLI_MANAGED_PROJECT='.$projectName)
                && $this->hasEnvironmentLine($env, 'SHIPPERCLI_MANAGED_WORKER='.$workerName)) {
                $undeclared[] = $workerName;
            }
        }

        return $undeclared;
    }

    /** @param array<string, mixed> $service */
    private function destroyOwnedCronService(EasyPanelClient $client, string $projectName, array $service): void
    {
        if (($service['type'] ?? null) !== 'box') {
            throw new \RuntimeException('Refusing to destroy a non-Box EasyPanel scheduler service.');
        }
        $inspected = $client->inspectBoxService($projectName, 'scheduler');
        $this->ownedWorkloadEnvironment($inspected, $projectName, 'CRON', 'scheduler');
        $client->destroyBoxService($projectName, 'scheduler');
        $this->assertServiceAbsent($client, $projectName, 'scheduler');
    }

    /** @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>}|null $inventory */
    private function reconcileDatabases(EasyPanelClient $client, object $project, string $projectName, ?array $inventory = null): void
    {
        $inventory ??= $client->listProjectsAndServices();
        $this->destroyDatabases($client, $projectName, $this->undeclaredDatabases($client, $project, $projectName, $inventory, false));
    }

    /** @param array<string, string> $databases service name => database type */
    private function destroyDatabases(EasyPanelClient $client, string $projectName, array $databases): void
    {
        foreach ($databases as $serviceName => $type) {
            try {
                $client->destroyDatabaseService($type, $projectName, $serviceName);
            } catch (\RuntimeException $exception) {
                // The deletion may have succeeded even if the acknowledgement was invalid.
                $remaining = $client->listProjectsAndServices();
                if ($this->findService($remaining, $projectName, $serviceName) !== null) {
                    throw $exception;
                }

                continue;
            }
            $this->assertServiceAbsent($client, $projectName, $serviceName);
        }
    }

    /**
     * Owned database services that reconciliation deletes, as service name => type.
     *
     * @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory
     * @return array<string, string>
     */
    private function undeclaredDatabases(EasyPanelClient $client, object $project, string $projectName, array $inventory, bool $removeDeclared = false): array
    {
        $desired = [];
        if (! $removeDeclared && $this->sectionDeclared($project, 'databases', 'databases') && method_exists($project, 'databases')) {
            foreach ($project->databases() as $database) {
                if (method_exists($database, 'name')) {
                    $desired[$this->databaseServiceName($database->name())] = true;
                }
            }
        }
        $undeclared = [];
        foreach ($inventory['services'] as $service) {
            $serviceName = (string) ($service['name'] ?? '');
            $type = (string) ($service['type'] ?? '');
            if (($service['projectName'] ?? null) !== $projectName || ! $this->isDatabaseType($type)
                || ! str_starts_with($serviceName, 'db-') || isset($desired[$serviceName])) {
                continue;
            }
            $inspected = $client->inspectDatabaseService($type, $projectName, $serviceName);
            $env = is_string($inspected['env'] ?? null) ? $inspected['env'] : '';
            if ($this->databaseCreatedMarkerMatches($env, $projectName, $serviceName)) {
                $undeclared[$serviceName] = $type;
            }
        }

        return $undeclared;
    }

    private function assertServiceAbsent(EasyPanelClient $client, string $projectName, string $serviceName): void
    {
        $remaining = $client->listProjectsAndServices();
        if ($this->findService($remaining, $projectName, $serviceName) !== null) {
            throw new \RuntimeException('EasyPanel service deletion remains unconfirmed; the target is still visible. Recheck before retrying.');
        }
    }

    private function isDatabaseType(string $type): bool
    {
        return in_array($type, ['mysql', 'mariadb', 'postgres', 'mongo', 'redis'], true);
    }

    private function databaseCreatedMarkerMatches(string $environment, string $projectName, string $serviceName): bool
    {
        return $this->hasEnvironmentLine($environment, self::MANAGED_MARKER)
            && $this->hasEnvironmentLine($environment, 'SHIPPERCLI_MANAGED_PROJECT='.$projectName)
            && $this->hasEnvironmentLine($environment, 'SHIPPERCLI_DATABASE_CREATED='.$this->databaseScopeHash($projectName, $serviceName));
    }

    private function databaseScopeHash(string $projectName, string $serviceName): string
    {
        return substr(hash('sha256', json_encode([$projectName, $serviceName], JSON_THROW_ON_ERROR)), 0, 24);
    }

    private function sectionDeclared(object $project, string $section, string $method): bool
    {
        if (method_exists($project, 'hasSection')) {
            return $project->hasSection($section);
        }

        return method_exists($project, $method);
    }

    private function assertUniqueWorkloadNames(object $project): void
    {
        foreach (['queues', 'cron'] as $section) {
            if (! $this->sectionDeclared($project, $section, $section) || ! method_exists($project, $section)) {
                continue;
            }
            $names = [];
            foreach ($project->{$section}() as $name => $workload) {
                if (method_exists($workload, 'enabled') && ! $workload->enabled()) {
                    continue;
                }
                $resolved = $this->slug((string) $name);
                if ($section === 'queues' && 'worker-'.$resolved === $this->serviceName()) {
                    throw new \InvalidArgumentException('EasyPanel application service name conflicts with a declared worker service.');
                }
                if (isset($names[$resolved])) {
                    throw new \InvalidArgumentException('EasyPanel '.$section.' names must remain distinct after normalization and truncation.');
                }
                $names[$resolved] = true;
            }
        }
    }

    private function databaseServiceName(string $name): string
    {
        return 'db-'.$this->slug($name);
    }

    /** @return array<string, string> */
    private function databaseEnvironmentPrefixes(object $project): array
    {
        $databases = $this->sectionDeclared($project, 'databases', 'databases') && method_exists($project, 'databases')
            ? $project->databases() : [];
        $configured = $this->config['database_environment_prefixes'] ?? [];
        if (! \is_array($configured)) {
            throw new \InvalidArgumentException('EasyPanel database_environment_prefixes must be a map of database names to environment prefixes.');
        }
        $prefixes = [];
        $serviceNames = [];
        foreach ($databases as $database) {
            if (! \is_object($database) || ! \method_exists($database, 'name')) {
                throw new \InvalidArgumentException('EasyPanel database declarations require a name.');
            }
            $name = $database->name();
            if (! \is_string($name) || \trim($name) === '') {
                throw new \InvalidArgumentException('EasyPanel database declarations require a nonempty string name.');
            }
            $serviceName = $this->databaseServiceName($name);
            if ($serviceName === $this->serviceName()) {
                throw new \InvalidArgumentException('EasyPanel application service name conflicts with a declared database service.');
            }
            if (isset($serviceNames[$serviceName])) {
                throw new \InvalidArgumentException('EasyPanel database names must resolve to distinct service names after normalization and truncation.');
            }
            $serviceNames[$serviceName] = true;
            $prefix = $configured[$name] ?? (\count($databases) === 1 ? 'DB' : null);
            if (! \is_string($prefix) || \preg_match('/\A[A-Z_][A-Z0-9_]*\z/', $prefix) !== 1) {
                throw new \InvalidArgumentException("EasyPanel database {$name} requires a valid database_environment_prefixes entry when multiple databases are declared.");
            }
            if (isset($prefixes[$name]) || \in_array($prefix, $prefixes, true)) {
                throw new \InvalidArgumentException('EasyPanel database names and environment prefixes must be unique.');
            }
            $prefixes[$name] = $prefix;
        }

        return $prefixes;
    }

    private function databaseUsername(object $database, string $type): string
    {
        if ($type === 'redis') {
            return 'default';
        }

        return method_exists($database, 'user') ? $this->databaseIdentifier($database->user()) : 'shipper';
    }

    private function databaseUsernameMatches(mixed $existing, string $username, string $type): bool
    {
        // Older releases exported the declaration's username for Redis.
        return $existing === $username || ($type === 'redis' && is_string($existing) && $existing !== '');
    }

    private function databaseType(object $database): string
    {
        $type = method_exists($database, 'type') ? strtolower(trim((string) $database->type())) : 'mysql';

        return match ($type) {
            'postgresql' => 'postgres',
            'mongodb' => 'mongo',
            default => $type,
        };
    }

    private function slug(string $value): string
    {
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($value));
        $slug = trim($slug, '-');

        return $slug !== '' ? substr($slug, 0, 48) : 'database';
    }

    /** @return array<int, string> */
    public function logs(object $project, object $profile, int $lines = 100): array
    {
        if ($this->profileName($profile) === 'preview'
            && $this->normalizeDomain($this->profileValue($profile, 'domain')) === null) {
            throw new \RuntimeException(self::PREVIEW_DOMAIN_ERROR);
        }

        $records = $this->getClient()->queryServiceLogs(
            $this->managedProjectName($project, $profile),
            $this->serviceName(),
            ['limit' => min(1000, max(1, $lines))],
        );

        return array_values(array_map(
            static function (array $record): string {
                foreach (['message', 'line', 'text'] as $field) {
                    if (is_string($record[$field] ?? null)) {
                        return $record[$field];
                    }
                }

                return (string) (json_encode($record, JSON_UNESCAPED_SLASHES) ?: '{}');
            },
            $records,
        ));
    }

    /** @return array<string, mixed> */
    public function status(object $project, object $profile): array
    {
        if ($this->profileName($profile) === 'preview'
            && $this->normalizeDomain($this->profileValue($profile, 'domain')) === null) {
            throw new \RuntimeException(self::PREVIEW_DOMAIN_ERROR);
        }

        $projectName = $this->managedProjectName($project, $profile);
        $serviceName = $this->serviceName();
        $service = $this->findService(
            $this->getClient()->listProjectsAndServices(),
            $projectName,
            $serviceName,
        );

        if ($service === null) {
            return [
                'provider' => $this->getName(),
                'state' => 'not_found',
                'project' => $projectName,
                'service' => $serviceName,
            ];
        }

        $inspection = $this->getClient()->inspectAppService($projectName, $serviceName);
        $serviceState = $inspection['status'] ?? $inspection['state'] ?? null;
        if (! is_string($serviceState) || preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/i', $serviceState) !== 1) {
            $serviceState = 'unknown';
        }
        if (strcasecmp($serviceState, 'unknown') === 0 && ($service['type'] ?? null) === 'app') {
            try {
                if ($this->getClient()->hasRunningAppContainer($projectName, $serviceName)) {
                    $serviceState = 'running';
                }
            } catch (\RuntimeException) {
                // Older panels or restricted tokens may not expose runtime inventory.
            }
        }

        return [
            'provider' => $this->getName(),
            'state' => $serviceState,
            'project' => $projectName,
            'service' => $serviceName,
        ];
    }

    protected function getClient(): EasyPanelClient
    {
        if ($this->client === null) {
            $this->client = new EasyPanelClient(
                $this->stringConfig('url'),
                $this->authToken(),
                $this->integerConfig('timeout', 30),
                $this->booleanConfig('verify_ssl', true),
            );
        }

        return $this->client;
    }

    /** @return array<int, string> */
    private function validateConnectionConfig(): array
    {
        $errors = [];
        $url = $this->stringConfig('url');
        if ($url === '' || ! \in_array(\parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $errors[] = 'EasyPanel URL must be a valid HTTP or HTTPS URL.';
        }

        if ($this->authToken() === '') {
            $errors[] = 'EasyPanel auth token is required.';
        }

        $prefix = $this->managedPrefix();
        if (! \preg_match('/^[a-z0-9][a-z0-9-]*-$/', $prefix)) {
            $errors[] = 'EasyPanel managed_prefix must be a lowercase slug ending in a hyphen.';
        }

        $serviceName = $this->serviceName();
        if ($serviceName === 'scheduler') {
            $errors[] = 'EasyPanel application service name conflicts with the reserved scheduler service.';
        }
        if (! \preg_match('/^[a-z0-9][a-z0-9-]*$/', $serviceName)) {
            $errors[] = 'EasyPanel service_name must be a lowercase slug.';
        }

        return $errors;
    }

    /** @param array<string, mixed> $source @return array<int, string> */
    private function validateSource(array $source): array
    {
        $type = $source['type'] ?? null;
        if (! \is_string($type) || ! \in_array($type, ['image', 'git', 'github', 'dockerfile'], true)) {
            return ['EasyPanel source.type must be image, git, github, or dockerfile.'];
        }

        return match ($type) {
            'image' => $this->requiredStringErrors($source, ['image'], 'EasyPanel image source'),
            'git' => $this->requiredStringErrors($source, ['repo'], 'EasyPanel Git source'),
            'github' => $this->requiredStringErrors($source, ['owner', 'repo'], 'EasyPanel GitHub source'),
            'dockerfile' => $this->requiredStringErrors($source, ['dockerfile'], 'EasyPanel Dockerfile source'),
        };
    }

    /** @param array<string, mixed> $source @param array<int, string> $keys @return array<int, string> */
    private function requiredStringErrors(array $source, array $keys, string $label): array
    {
        $errors = [];
        foreach ($keys as $key) {
            if (! \is_string($source[$key] ?? null) || \trim($source[$key]) === '') {
                $errors[] = $label.' requires '.$key.'.';
            }
        }

        return $errors;
    }

    /** @param array<string, mixed> $source */
    private function configureSource(
        EasyPanelClient $client,
        string $projectName,
        string $serviceName,
        array $source,
        object $profile,
    ): void {
        $type = (string) $source['type'];
        $ref = \is_string($source['ref'] ?? null) ? $source['ref'] : $this->profileBranch($profile);
        $path = \is_string($source['path'] ?? null) ? $source['path'] : '/';

        match ($type) {
            'image' => $client->updateImageSource($projectName, $serviceName, (string) $source['image']),
            'git' => $client->updateGitSource($projectName, $serviceName, (string) $source['repo'], $ref, $path),
            'github' => $client->updateGithubSource(
                $projectName,
                $serviceName,
                (string) $source['owner'],
                (string) $source['repo'],
                $ref,
                $path,
            ),
            'dockerfile' => $client->updateDockerfileSource($projectName, $serviceName, (string) $source['dockerfile']),
            default => throw new \RuntimeException('Unsupported EasyPanel source type.'),
        };
    }

    /** @return array<string, mixed>|null */
    private function source(object $project, object $profile): ?array
    {
        $profileSource = $this->profileValue($profile, 'source');
        if (\is_array($profileSource)) {
            return $profileSource;
        }

        if (\is_array($this->config['source'] ?? null)) {
            return $this->config['source'];
        }

        $image = $this->profileValue($profile, 'image') ?? ($this->config['image'] ?? null);
        if (\is_string($image) && $image !== '') {
            return ['type' => 'image', 'image' => $image];
        }

        $repository = $this->projectRepository($project);
        $name = $repository['name'] ?? null;
        if (! \is_string($name) || $name === '') {
            return null;
        }

        $provider = \is_string($repository['provider'] ?? null) ? \strtolower($repository['provider']) : '';
        $repo = $name;
        if (! \preg_match('#^(https?://|ssh://|git@)#', $repo)) {
            $repo = match ($provider) {
                'github' => 'https://github.com/'.$repo.'.git',
                'gitlab' => 'https://gitlab.com/'.$repo.'.git',
                'bitbucket' => 'https://bitbucket.org/'.$repo.'.git',
                default => '',
            };
        }

        return $repo === '' ? null : [
            'type' => 'git',
            'repo' => $repo,
            'ref' => $this->profileBranch($profile),
            'path' => '/',
        ];
    }

    /** @param array<string, mixed> $source */
    private function sourceDescription(array $source): string
    {
        return match ($source['type'] ?? null) {
            'image' => 'container image source',
            'git' => 'Git source',
            'github' => 'GitHub source',
            'dockerfile' => 'Dockerfile source',
            default => 'application source',
        };
    }

    /** @param array<string, string> $additional */
    private function environment(string $projectName, object $profile, array $additional = [], string $existing = '', ?object $project = null): string
    {
        $lines = $existing === '' ? [] : [$existing];
        foreach ([$this->config['env'] ?? null, $this->canonicalEnvironment($project), $this->profileValue($profile, 'env'), $this->profileValue($profile, 'environment'), $this->canonicalEnvironment($profile)] as $value) {
            if (\is_string($value) && \trim($value) !== '') {
                $lines[] = \trim($value);
            } elseif (\is_array($value)) {
                foreach ($value as $key => $item) {
                    if (\is_string($key) && (\is_scalar($item) || $item === null)) {
                        $lines[] = $this->environmentLine($key, (string) $item);
                    }
                }
            }
        }

        foreach ($additional as $key => $value) {
            $lines[] = $this->environmentLine($key, $value);
        }

        $lines[] = self::MANAGED_MARKER;
        $lines[] = 'SHIPPERCLI_MANAGED_PROJECT='.$projectName;
        $lines[] = 'SHIPPERCLI_PROFILE='.$this->profileName($profile);

        return \implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    private function canonicalEnvironment(?object $source): array
    {
        $environment = $source !== null && \method_exists($source, 'environment') ? $source->environment() : null;
        $variables = \is_object($environment) && \method_exists($environment, 'variables') ? $environment->variables() : [];

        return \is_array($variables) ? $variables : [];
    }

    private function environmentLine(string $key, string $value): string
    {
        if (\preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) !== 1) {
            throw new \InvalidArgumentException('EasyPanel environment variable names must be valid identifiers.');
        }
        if ($value === '' || \preg_match('/[\s#=\\\\"\x27$]/', $value) === 1) {
            $value = '"'.\str_replace(['\\', '"', '$', "\r", "\n"], ['\\\\', '\\"', '\\$', '\\r', '\\n'], $value).'"';
        }

        return $key.'='.$value;
    }

    /** @param array<string, mixed> $service */
    private function ownedWorkloadEnvironment(array $service, string $projectName, string $kind, string $name): string
    {
        $value = $service['env'] ?? '';
        if (\is_array($value)) $value = $value['content'] ?? '';
        $env = \is_string($value) ? $value : '';
        if (! $this->hasEnvironmentLine($env, self::MANAGED_MARKER)
            || ! $this->hasEnvironmentLine($env, 'SHIPPERCLI_MANAGED_PROJECT='.$projectName)
            || ! $this->hasEnvironmentLine($env, 'SHIPPERCLI_MANAGED_'.$kind.'='.$name)) {
            throw new \RuntimeException("Refusing to modify EasyPanel workload {$name} without matching Shipper ownership markers.");
        }

        return $env;
    }

    private function hasEnvironmentLine(string $env, string $line): bool
    {
        [$key, $expected] = explode('=', $line, 2);
        try {
            $probe = '__SHIPPER_ENV_END_'.\bin2hex(\random_bytes(16));
            $values = \Dotenv\Dotenv::parse($env."\n".$probe."=1\n");
            if (($values[$probe] ?? null) !== '1') {
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return ($values[$key] ?? null) === $expected;
    }

    /** @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory */
    private function projectExists(array $inventory, string $projectName): bool
    {
        foreach ($inventory['projects'] as $project) {
            if (($project['name'] ?? null) === $projectName) {
                return true;
            }
        }

        return false;
    }

    /** @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory @return array<string, mixed>|null */
    private function findService(array $inventory, string $projectName, string $serviceName): ?array
    {
        foreach ($inventory['services'] as $service) {
            if (($service['projectName'] ?? null) === $projectName && ($service['name'] ?? null) === $serviceName) {
                return $service;
            }
        }

        return null;
    }

    /** @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory */
    private function projectHasServices(array $inventory, string $projectName): bool
    {
        foreach ($inventory['services'] as $service) {
            if (($service['projectName'] ?? null) === $projectName) {
                return true;
            }
        }

        return false;
    }

    private function reconcileAppDomain(EasyPanelClient $client, string $projectName, string $serviceName, ?string $host): void
    {
        if ($host === null && ! $this->booleanConfig('automatic_domain', true)) {
            return;
        }

        $domains = $client->listDomains($projectName, $serviceName);
        $automatic = $host === null;
        if ($automatic) {
            $prefix = \strtolower($serviceName.'-'.$projectName.'.');
            if ($domains !== [] && ! \array_filter(
                $domains,
                static fn (array $domain): bool => \str_starts_with(\strtolower($domain['host']), $prefix),
            )) {
                return;
            }
            $base = $client->serviceBaseDomain();
            if ($base === null) {
                return;
            }
            $host = $prefix.$base;
            if (! \filter_var($host, \FILTER_VALIDATE_DOMAIN, \FILTER_FLAG_HOSTNAME)) {
                throw new \RuntimeException('The derived EasyPanel domain is invalid. Configure a profile domain.');
            }
        }

        $port = $this->integerConfig('port', 80);
        $protocol = $this->stringConfig('protocol', 'http');
        $matchingBinding = false;
        $generatedHostPresent = false;
        foreach ($domains as $domain) {
            if (\strcasecmp($domain['host'], $host) !== 0) {
                continue;
            }
            $generatedHostPresent = $automatic;
            if (\is_string($domain['path'] ?? null) && $domain['path'] !== '/') {
                continue;
            }
            if (! $client->matchesHttpsBinding($domain, $projectName, $serviceName, $port, $protocol)) {
                throw new \RuntimeException('An existing EasyPanel root domain does not match the requested HTTPS binding. Review the route in EasyPanel before retrying.');
            }
            $matchingBinding = true;
        }

        if ($generatedHostPresent && ! $matchingBinding) {
            throw new \RuntimeException('The generated EasyPanel hostname has no matching HTTPS root binding. Review the route in EasyPanel before retrying.');
        }
        if ($matchingBinding || ($automatic && $domains !== [])) {
            return;
        }
        $client->createDomain($projectName, $serviceName, $host, $port, $protocol);
    }

    private function managedProjectName(object $project, object $profile): string
    {
        $domain = $this->profileName($profile) === 'preview'
            ? $this->normalizeDomain($this->profileValue($profile, 'domain'))
            : null;

        return $this->scopedProjectName($project, $profile, $domain);
    }

    private function scopedProjectName(object $project, object $profile, ?string $domain): string
    {
        $identity = [$this->projectName($project), $this->profileName($profile)];
        if ($domain !== null) {
            $identity[] = $domain;
        }
        $scope = json_encode($identity, JSON_THROW_ON_ERROR);

        return $this->legacyManagedProjectName($project, $profile).'-'.substr(hash('sha256', $scope), 0, 20);
    }

    /** @param array{projects: array<int, array<string, mixed>>, services: array<int, array<string, mixed>>} $inventory */
    private function hasLegacyTarget(array $inventory, object $project, object $profile): bool
    {
        return $this->projectExists($inventory, $this->legacyManagedProjectName($project, $profile))
            || ($this->profileName($profile) === 'preview'
                && $this->projectExists($inventory, $this->scopedProjectName($project, $profile, null)));
    }

    private function legacyManagedProjectName(object $project, object $profile): string
    {
        return $this->managedPrefix().$this->slugify($this->projectName($project)).'-'.$this->slugify($this->profileName($profile));
    }

    private function managedPrefix(): string
    {
        return $this->stringConfig('managed_prefix', 'shipper-');
    }

    private function serviceName(): string
    {
        return $this->stringConfig('service_name', 'app');
    }

    private function previewSiteId(string $projectName, string $serviceName): int
    {
        $id = (int) hexdec(substr(hash('sha256', $projectName."\0".$serviceName), 0, PHP_INT_SIZE === 8 ? 15 : 7));

        return $id > 0 ? $id : 1;
    }

    private function authToken(): string
    {
        $token = $this->config['auth_token'] ?? ($this->config['token'] ?? '');

        return \is_string($token) ? $token : '';
    }

    private function projectName(object $project): string
    {
        return \method_exists($project, 'name') ? (string) $project->name() : 'unknown';
    }

    /** @return array<string, mixed> */
    private function projectRepository(object $project): array
    {
        $repository = \method_exists($project, 'repository') ? $project->repository() : [];

        return \is_array($repository) ? $repository : [];
    }

    private function profileName(object $profile): string
    {
        return \method_exists($profile, 'name') ? (string) $profile->name() : 'unknown';
    }

    private function profileBranch(object $profile): string
    {
        return \method_exists($profile, 'branch') ? (string) $profile->branch() : 'main';
    }

    private function profileValue(object $profile, string $key): mixed
    {
        return \method_exists($profile, 'get') ? $profile->get($key) : null;
    }

    private function normalizeDomain(mixed $value): ?string
    {
        if (! \is_string($value) || \trim($value) === '') {
            return null;
        }

        $candidate = \trim($value);
        $host = \parse_url(\str_contains($candidate, '://') ? $candidate : 'https://'.$candidate, PHP_URL_HOST);
        if (! \is_string($host) || $host === '' || ! \filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }

        return \strtolower($host);
    }

    private function slugify(string $value): string
    {
        $slug = (string) \preg_replace('/[^a-z0-9]+/', '-', \strtolower($value));
        $slug = \trim($slug, '-');

        return $slug !== '' ? $slug : 'unnamed';
    }

    private function databaseIdentifier(string $value): string
    {
        $identifier = (string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($value));
        $identifier = trim($identifier, '_');
        if ($identifier === '' || ! preg_match('/^[a-z]/', $identifier)) {
            $identifier = 'db_'.$identifier;
        }

        return substr($identifier, 0, 63);
    }

    /** @param array<string, mixed> $source */
    private function privateRepository(array $source): bool
    {
        return ($source['private'] ?? $this->config['private_repository'] ?? false) === true;
    }

    private function cronWebhookToken(string $projectName, string $name): string
    {
        $configured = $this->stringConfig('cron_webhook_token');
        if ($configured !== '') {
            return $configured;
        }

        return hash_hmac('sha256', $projectName.'/'.$name, $this->authToken());
    }

    private function stringConfig(string $key, string $default = ''): string
    {
        $value = $this->config[$key] ?? $default;

        return \is_string($value) ? $value : $default;
    }

    private function integerConfig(string $key, int $default): int
    {
        $value = $this->config[$key] ?? $default;

        return \is_int($value) || \is_numeric($value) ? (int) $value : $default;
    }

    private function booleanConfig(string $key, bool $default): bool
    {
        $value = $this->config[$key] ?? $default;

        return \is_bool($value) ? $value : $default;
    }
}
