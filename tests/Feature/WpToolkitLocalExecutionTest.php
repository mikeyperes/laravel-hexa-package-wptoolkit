<?php

namespace hexa_package_wptoolkit\Tests\Feature;

use Tests\TestCase;
use hexa_package_whm\Models\WhmServer;
use hexa_package_wptoolkit\Services\WpToolkitService;

/** Commands run on this server itself when the settings say so. */
final class WpToolkitLocalExecutionTest extends TestCase
{
    /** Prepares the tables and settings for one test. */
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('wptoolkit.cli.local_binary_path', '/bin/true');
        config()->set('wptoolkit.cli.local_binary_candidates', ['/bin/true']);
        config()->set('wptoolkit.execution.require_privilege_bridge', false);
    }

    /** Forced local mode uses local shell connection. */
    public function test_forced_local_mode_uses_local_shell_connection(): void
    {
        config()->set('wptoolkit.execution.mode', 'local');

        /** @var WpToolkitService $service */
        $service = app(WpToolkitService::class);

        $server = new WhmServer();
        $server->id = 236;
        $server->hostname = '192.0.2.236';

        $this->assertSame('local', $service->connectionMode($server));

        $connection = $service->getConnection($server);

        $this->assertTrue($connection['success']);
        $this->assertSame(
            'HEXA_LOCAL_OK',
            trim($connection['connection']->exec('printf HEXA_LOCAL_OK'))
        );
    }

    /** Auto mode uses local execution in production. */
    public function test_auto_mode_uses_local_execution_in_production(): void
    {
        config()->set('wptoolkit.execution.mode', 'auto');
        config()->set('wptoolkit.execution.force_local_in_production', true);
        $this->app->detectEnvironment(static fn () => 'production');

        /** @var WpToolkitService $service */
        $service = app(WpToolkitService::class);

        $server = new WhmServer();
        $server->id = 236;
        $server->hostname = '192.0.2.236';

        $this->assertSame('production', app()->environment());
        $this->assertSame('local', $service->connectionMode($server));
        $this->assertSame('WP Toolkit (local)', $service->connectionLabel($server));
    }
}
