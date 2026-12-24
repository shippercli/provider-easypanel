<?php

declare(strict_types=1);

namespace ShipperCli\ProviderEasyPanel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ShipperCli\ProviderEasyPanel\EasyPanelClient;
use ShipperCli\ProviderEasyPanel\EasyPanelProvider;

final class SchedulerSourceRefTest extends TestCase
{
    /** @param array<string, string> $source */
    #[DataProvider('sources')]
    public function testSchedulerClonesTheRevisionTheApplicationDeploys(array $source, string $expected): void
    {
        $refs = [];
        $environments = [];
        $client = new EasyPanelClient('https://fixture.test', 'synthetic', transport: static function (string $procedure, array $input) use (&$refs, &$environments): array {
            if ($procedure === 'projects.listProjectsAndServices') {
                return ['projects' => [], 'services' => []];
            }
            if (\str_ends_with($procedure, '.updateEnv')) {
                $environments[$input['serviceName']] = $input['env'];
            }
            if ($procedure === 'createAppService') {
                $environments[$input['serviceName']] = $input['env'];
            }
            if (\str_ends_with($procedure, '.inspectService')) {
                return ['env' => $environments[$input['serviceName']]];
            }
            if ($procedure === 'gitBoxClone') {
                $refs['scheduler'] = $input['branch'];
            } elseif (\str_starts_with($procedure, 'services.app.updateSource')) {
                $refs['app'] = $input['ref'];
            }

            return [];
        });
        $provider = new EasyPanelProvider([
            'url' => 'https://fixture.test', 'auth_token' => 'synthetic', 'automatic_domain' => false, 'source' => $source,
        ], $client);
        $project = new class {
            public function name(): string { return 'fixture'; }
            /** @return array<string, object> */
            public function cron(): array { return ['daily' => new class {}]; }
        };
        $profile = new class {
            public function name(): string { return 'production'; }
            public function branch(): string { return 'main'; }
            public function get(string $key): mixed { return null; }
        };

        self::assertTrue($provider->apply($project, $profile), $provider->getLastError());
        self::assertSame(['app' => $expected, 'scheduler' => $expected], $refs);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function sources(): iterable
    {
        yield 'git ref' => [['type' => 'git', 'repo' => 'https://github.com/example/app.git', 'ref' => 'release'], 'release'];
        yield 'github ref' => [['type' => 'github', 'owner' => 'example', 'repo' => 'app', 'ref' => 'release'], 'release'];
        yield 'profile branch fallback' => [['type' => 'git', 'repo' => 'https://github.com/example/app.git'], 'main'];
    }
}
