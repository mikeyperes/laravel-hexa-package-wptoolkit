<?php

namespace Tests\Unit;

use hexa_package_whm\Models\WhmServer;
use hexa_package_wptoolkit\Services\Concerns\ManagesLogins;
use hexa_package_wptoolkit\Support\LocalShellConnection;
use Tests\TestCase;

/** Verify login links against the package configuration without writing to a site. */
class WordPressLoginUrlGenerationTest extends TestCase
{
    public function test_login_bootstrap_requires_an_absolute_account_path(): void
    {
        $harness = new WordPressLoginHarness();

        $result = $harness->generateWordPressLoginUrl(
            new WhmServer(['name' => 'Local']),
            'home/client/public_html',
            'client',
            'administrator',
            'https://example.com'
        );

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('absolute path', $result['error']);
        $this->assertSame([], $harness->commands);
    }

    /** Verify both the reported lifetime and the expiry enforced by the generated login file. */
    public function test_wordpress_login_uses_the_default_and_configured_lifetime(): void
    {
        $this->assertSame(43200, config('wptoolkit.login_ttl_seconds'));

        $this->assertLoginLifetime(43200);

        config()->set('wptoolkit.login_ttl_seconds', 907);
        $this->assertLoginLifetime(907);
    }

    /** Allow for the second to roll over while the login file is being generated. */
    private function assertLoginLifetime(int $seconds): void
    {
        $harness = new WordPressLoginHarness();
        $started = time();
        $result = $harness->generateWordPressLoginUrl(
            new WhmServer(['name' => 'Local']),
            '/home/client/public_html',
            'client',
            'administrator',
            'https://example.com'
        );
        $finished = time();

        $this->assertTrue($result['success']);
        $this->assertSame($seconds, $result['expires_in']);
        $plugin = $harness->loginFile();
        $this->assertSame(1, preg_match('/\$expiry = (\d+);/', $plugin, $matches));
        $expiry = (int) $matches[1];
        $this->assertGreaterThanOrEqual($started + $seconds, $expiry);
        $this->assertLessThanOrEqual($finished + $seconds, $expiry);
        $this->assertStringContainsString('if (time() > '.$expiry.') { @unlink(__FILE__); }', $plugin);
    }

    public function test_login_bootstrap_is_verified_concurrency_safe_and_uncached(): void
    {
        $harness = new WordPressLoginHarness();

        $result = $harness->generateWordPressLoginUrl(
            new WhmServer(['name' => 'Local']),
            '/home/client/public_html',
            'client',
            'administrator',
            'https://example.com',
            'wp-admin/post.php?post=42&action=edit'
        );

        $this->assertTrue($result['success']);
        $this->assertStringStartsWith(
            'https://example.com/wp-admin/admin-ajax.php?action=hws_auto_login&hws_login_token=',
            $result['url']
        );
        $this->assertTrue($harness->filesystemCommandWrapped);
        $this->assertCount(1, $harness->commands);
        $command = $harness->commands[0];
        $this->assertStringContainsString("'/home/client/public_html/wp-content/mu-plugins'", $command);
        $this->assertMatchesRegularExpression('/hws-auto-login-[a-f0-9]{20}\.php/', $command);
        $this->assertStringNotContainsString('/hws-auto-login.php', $command);
        $this->assertStringContainsString('test -s', $command);

        $plugin = $harness->loginFile();
        $this->assertIsString($plugin);
        $this->assertStringContainsString('hash_equals($token, $provided_token)', $plugin);
        $this->assertStringContainsString("\$validate('https://example.com/wp-admin/post.php?post=42&action=edit', admin_url())", $plugin);
        $this->assertStringContainsString('wp_validate_redirect($value,', $plugin);
        $this->assertStringContainsString("wp_parse_url(home_url(), PHP_URL_HOST)", $plugin);
        $this->assertStringNotContainsString("provided_token)) {\n        @unlink", $plugin);
    }

    public function test_login_bootstrap_does_not_return_a_url_when_write_verification_fails(): void
    {
        $harness = new WordPressLoginHarness();
        $harness->writeResult = [
            'exit_code' => 1,
            'clean_output' => 'permission denied',
            'raw_output' => 'permission denied',
        ];

        $result = $harness->generateWordPressLoginUrl(
            new WhmServer(['name' => 'Local']),
            '/home/client/public_html',
            'client',
            'administrator',
            'https://example.com'
        );

        $this->assertFalse($result['success']);
        $this->assertArrayNotHasKey('url', $result);
        $this->assertStringContainsString('write and verify', $result['error']);
    }
}

class WordPressLoginHarness
{
    use ManagesLogins;

    /** @var array<int, string> */
    public array $commands = [];

    public bool $filesystemCommandWrapped = false;

    /** @var array{exit_code: int, clean_output: string, raw_output: string} */
    public array $writeResult = [
        'exit_code' => 0,
        'clean_output' => 'MU_PLUGIN_OK',
        'raw_output' => 'MU_PLUGIN_OK',
    ];

    public object $generic;

    public function __construct()
    {
        $this->generic = new class {
            public function log(...$arguments): void
            {
            }
        };
    }

    /** Decode the intercepted write so assertions inspect the file WordPress would load. */
    public function loginFile(): string
    {
        preg_match("/printf %s '([^']+)' \\| base64 -d/", $this->commands[0], $matches);
        return base64_decode($matches[1] ?? '', true) ?: '';
    }

    public function getConnection(WhmServer $server): array
    {
        return ['success' => true, 'connection' => new LocalShellConnection()];
    }

    protected function localFilesystemCommand(LocalShellConnection $connection, string $command): string
    {
        $this->filesystemCommandWrapped = true;

        return $command;
    }

    protected function runCommandWithExitCode(LocalShellConnection $connection, string $command): array
    {
        $this->commands[] = $command;

        return $this->writeResult;
    }

    public function disconnectCachedConnection(?WhmServer $server = null, mixed $connection = null): void
    {
    }
}
