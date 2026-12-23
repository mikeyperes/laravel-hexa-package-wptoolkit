<?php

namespace hexa_package_wptoolkit\Services\Concerns;

use hexa_package_whm\Models\WhmServer;
use hexa_package_wptoolkit\Support\LocalShellConnection;
use phpseclib3\Net\SSH2;

/**
 * ManagesLogins — WordPress, cPanel, and WHM login URL generation.
 */
trait ManagesLogins
{
    /**
     * Generate a one-click WordPress admin login URL.
     *
     * Deploys a temporary mu-plugin that auto-authenticates and self-deletes
     * after use or expiry. The WordPress link lifetime comes from wptoolkit.login_ttl_seconds.
     *
     * @param WhmServer $server    The WHM server
     * @param string    $wpPath    Full path to WordPress install
     * @param string    $username  cPanel username (file owner)
     * @param string    $wpUser    WordPress username to log in as
     * @param string    $siteUrl   The site URL for building the login link
     * @return array{success: bool, url?: string, expires_in?: int, error?: string}
     */
    public function generateWordPressLoginUrl(WhmServer $server, string $wpPath, string $username, string $wpUser, string $siteUrl, string $redirectPath = ''): array
    {
        $wpPath = rtrim(trim($wpPath), '/');
        $username = strtolower(trim($username));
        $siteUrl = rtrim(trim($siteUrl), '/');
        if (
            preg_match('/\A[a-z][a-z0-9_]{0,15}\z/', $username) !== 1
            || !str_starts_with($wpPath.'/', '/home/'.$username.'/')
        ) {
            return [
                'success' => false,
                'error' => 'The WordPress install must use an absolute path inside its cPanel account.',
            ];
        }
        if (
            filter_var($siteUrl, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($siteUrl, PHP_URL_SCHEME)) !== 'https'
            || (string) parse_url($siteUrl, PHP_URL_HOST) === ''
        ) {
            return ['success' => false, 'error' => 'A valid HTTPS WordPress site URL is required.'];
        }

        try {
            $target = $this->normalizeWordPressLoginTarget($siteUrl, $redirectPath);
        } catch (\InvalidArgumentException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        $this->generic->log('info', '[WpToolkit] generateWordPressLoginUrl', [
            'server'  => $server->name,
            'wp_path' => $wpPath,
            'wp_user' => $wpUser,
        ]);

        $ssh = $this->getConnection($server);
        if (!$ssh['success']) {
            return $ssh;
        }

        $connection = $ssh['connection'];

        $token = bin2hex(random_bytes(32));
        $ttl = (int) config('wptoolkit.login_ttl_seconds');
        $expiry = time() + $ttl;

        $muPlugin = <<<'PHP'
<?php
/**
 * HWS Auto-Login — temporary mu-plugin, self-deletes after use or expiry.
 */
if (!defined('ABSPATH')) exit;
add_action('init', function() {
    if (empty($_GET['hws_login_token'])) return;
    $token = '__TOKEN__';
    $expiry = __EXPIRY__;
    $wp_user = '__WP_USER__';
    $provided_token = (string) wp_unslash($_GET['hws_login_token']);
    if (!hash_equals($token, $provided_token)) return;
    // Validate with WordPress and restrict even filtered allowed hosts to this site.
    $validate = static function ($value, $fallback) {
        if (!is_string($value) || $value === '') return $fallback;
        $value = wp_validate_redirect($value, '');
        if ($value === '') return $fallback;
        $host = wp_parse_url($value, PHP_URL_HOST);
        if ($host && strcasecmp($host, wp_parse_url(home_url(), PHP_URL_HOST)) !== 0) return $fallback;
        return $value;
    };
    $target = $validate('__REDIRECT__', admin_url());
    $target = $validate(isset($_GET['redirect_to']) ? wp_unslash($_GET['redirect_to']) : '', $target);
    if (time() > $expiry) {
        @unlink(__FILE__);
        if (is_user_logged_in()) { wp_safe_redirect($target); exit; }
        wp_die('Login link expired.', 'Login link expired', [
            'response' => 410, 'link_url' => wp_login_url($target),
            'link_text' => 'Go to the login page',
        ]);
    }
    $user = get_user_by('login', $wp_user);
    if (!$user || !in_array('administrator', (array) $user->roles, true)) {
        @unlink(__FILE__);
        wp_die('Administrator not found.');
    }
    // Unlink is atomic: only one request can consume this file successfully.
    if (!@unlink(__FILE__)) wp_die('Login link already used or unavailable.');
    wp_set_auth_cookie($user->ID, true);
    wp_set_current_user($user->ID);
    wp_safe_redirect($target);
    exit;
}, 1);
if (time() > __EXPIRY__) { @unlink(__FILE__); }
PHP;

        $muPlugin = str_replace('__TOKEN__', $token, $muPlugin);
        $muPlugin = str_replace('__EXPIRY__', (string) $expiry, $muPlugin);
        $muPlugin = str_replace('__WP_USER__', addslashes($wpUser), $muPlugin);
        $muPlugin = str_replace('__REDIRECT__', addslashes($target), $muPlugin);

        $b64 = base64_encode($muPlugin);
        $escapedUser = escapeshellarg($username);
        $muDir = $wpPath . '/wp-content/mu-plugins';
        $filePath = $muDir . '/hws-auto-login-' . substr(hash('sha256', $token), 0, 20) . '.php';
        $escapedFile = escapeshellarg($filePath);

        $cmd = "mkdir -p " . escapeshellarg($muDir)
            . " && chown {$escapedUser}:{$escapedUser} " . escapeshellarg($muDir)
            . " && printf %s " . escapeshellarg($b64) . " | base64 -d > {$escapedFile}"
            . " && chown {$escapedUser}:{$escapedUser} {$escapedFile}"
            . " && chmod 644 {$escapedFile}"
            . " && test -s {$escapedFile}"
            . " && echo 'MU_PLUGIN_OK'";

        try {
            $write = $this->runCommandWithExitCode(
                $connection,
                $this->localFilesystemCommand($connection, $cmd)
            );
        } finally {
            $this->disconnectCachedConnection($server, $connection);
        }
        $output = trim((string) ($write['clean_output'] ?? $write['raw_output'] ?? ''));

        if (($write['exit_code'] ?? 1) !== 0 || !str_contains($output, 'MU_PLUGIN_OK')) {
            $this->generic->log('error', '[WpToolkit] WordPress login bootstrap write failed', [
                'site' => $siteUrl,
                'wp_path' => $wpPath,
                'exit_code' => $write['exit_code'] ?? null,
                'output' => \Illuminate\Support\Str::limit($output, 300),
            ]);

            return [
                'success' => false,
                'error'   => 'Failed to write and verify the one-click login bootstrap.',
            ];
        }

        // admin-ajax is uncached and remains public when a custom wp-login slug is active.
        $loginUrl = $siteUrl . '/wp-admin/admin-ajax.php?action=hws_auto_login&hws_login_token=' . $token;

        if ($redirectPath !== '') {
            $loginUrl .= '&redirect_to=' . rawurlencode($target);
        }

        $this->generic->log('info', '[WpToolkit] WordPress login URL generated', [
            'site' => $siteUrl, 'wp_user' => $wpUser, 'ttl' => $ttl,
        ]);

        return [
            'success'    => true,
            'url'        => $loginUrl,
            'target'     => $target,
            'expires_in' => $ttl,
            'wp_user'    => $wpUser,
        ];
    }

    /**
     * Root-relative paths target the site; bare legacy paths target wp-admin.
     * Reject external authorities before creating any login bootstrap.
     */
    public function normalizeWordPressLoginTarget(string $siteUrl, string $target): string
    {
        $siteUrl = rtrim($siteUrl, '/');
        $target = trim($target);
        if ($target === '') return $siteUrl . '/wp-admin/';
        if (preg_match('/[\\\\\x00-\x20\x7f]/', $target) || str_starts_with($target, '//')) {
            throw new \InvalidArgumentException('Redirect target must be a URL or path on the same WordPress site.');
        }
        if (!str_starts_with($target, '/') && !parse_url($target, PHP_URL_SCHEME)) {
            $target = $siteUrl . (str_starts_with($target, 'wp-admin') ? '/' : '/wp-admin/') . $target;
        } elseif (str_starts_with($target, '/')) {
            $origin = parse_url($siteUrl);
            $target = $origin['scheme'] . '://' . $origin['host']
                . (isset($origin['port']) ? ':' . $origin['port'] : '') . $target;
        }
        $parts = parse_url($target);
        if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || strcasecmp($parts['host'] ?? '', parse_url($siteUrl, PHP_URL_HOST)) !== 0
            || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? null) !== (parse_url($siteUrl, PHP_URL_PORT) ?: null)) {
            throw new \InvalidArgumentException('Redirect target must be on the same WordPress site; another domain is not allowed.');
        }
        return $target;
    }

    /**
     * Resolve an explicit or default administrator and generate its login in one call.
     * Callers supply an exact installation binding from managed inventory.
     * Credential-bearing discovery results remain inside the service.
     */
    public function generateWordPressLoginUrlForInstall(
        WhmServer $server,
        int $installId,
        string $wpPath,
        string $username,
        string $siteUrl,
        string $preferredUser = '',
        string $redirectPath = '',
    ): array {
        $ssh = $this->getConnection($server);
        if (! ($ssh['success'] ?? false)) {
            return ['success' => false, 'error' => 'Unable to connect to the WordPress host.'];
        }

        $explicitUser = $preferredUser !== '';

        try {
            if (! $explicitUser) {
                // Read only the preferred username, never passwords or DB credentials.
                $query = 'SELECT value FROM InstanceProperties WHERE instanceId = '.(int) $installId
                    ." AND name = 'login' LIMIT 1";
                $stored = $this->runCommandWithExitCode($ssh['connection'],
                    'sqlite3 /usr/local/cpanel/3rdparty/wp-toolkit/var/wp-toolkit.sqlite3 '.escapeshellarg($query).' 2>/dev/null');
                if (($stored['exit_code'] ?? 1) === 0) {
                    $preferredUser = trim((string) ($stored['clean_output'] ?? ''));
                }
            }

            // CRITICAL - see BUGLOG.md LOGIN-BUG-003: only default selection may fall back.
            $php = str_replace(['__PREFERRED__', '__EXPLICIT__'],
                [var_export($preferredUser, true), var_export($explicitUser, true)], <<<'PHP'
$preferred = __PREFERRED__;
$explicit = __EXPLICIT__;
$user = $preferred !== '' ? get_user_by('login', $preferred) : false;
if (!$explicit && (!$user || !in_array('administrator', (array) $user->roles, true))) {
    $ids = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID',
        'orderby' => 'ID', 'order' => 'ASC',
        'count_total' => false, 'cache_results' => false]);
    $user = $ids ? get_user_by('id', $ids[0]) : false;
}
if (!$user || !in_array('administrator', (array) $user->roles, true)) {
    echo wp_json_encode(['success' => false,
        'error' => $explicit ? 'The requested user is not an administrator.' : 'No administrator found.']);
} else {
    echo wp_json_encode(['success' => true, 'wp_user' => $user->user_login]);
}
PHP);
            $lookup = $this->wpCliEval($server, $installId, $php);
            $admin = ($lookup['success'] ?? false) ? $this->extractJsonObject($lookup['stdout'] ?? '') : null;
            if (! ($admin['success'] ?? false) || empty($admin['wp_user'])) {
                return ['success' => false, 'error' => $admin['error'] ?? 'Could not resolve the intended administrator.'];
            }

            return $this->generateWordPressLoginUrl($server, $wpPath, $username, $admin['wp_user'], $siteUrl, $redirectPath);
        } finally {
            $this->disconnectCachedConnection($server);
        }
    }

    /**
     * Generate a one-click cPanel login URL for a cPanel account.
     *
     * The WHM package sets link expiry and creates the cPanel session on click.
     *
     * @param WhmServer $server   The WHM server
     * @param string    $username The cPanel username
     * @return array{success: bool, url?: string, error?: string}
     */
    public function generateCpanelLoginUrl(WhmServer $server, string $username): array
    {
        $this->generic->log('info', '[WpToolkit] generateCpanelLoginUrl', [
            'server' => $server->name, 'username' => $username,
        ]);

        return $this->whm->createLoginLink($server, $username, 'cpaneld');
    }

    /**
     * Generate a one-click WHM reseller login URL.
     *
     * The WHM package sets link expiry and creates the reseller session on click.
     *
     * @param WhmServer $server   The WHM server
     * @param string    $username The reseller username
     * @return array{success: bool, url?: string, error?: string}
     */
    public function generateWhmResellerLoginUrl(WhmServer $server, string $username): array
    {
        $this->generic->log('info', '[WpToolkit] generateWhmResellerLoginUrl', [
            'server' => $server->name, 'username' => $username,
        ]);

        return $this->whm->createLoginLink($server, $username, 'whostmgrd');
    }

    /**
     * Extract a JSON object or array from a string that may contain non-JSON text.
     *
     * Finds the first { or [ and its matching closing bracket, then decodes.
     *
     * @param string $output Raw output that may contain JSON
     * @return array|null Decoded JSON as associative array, or null on failure
     */
    protected function extractJsonObject(string $output): ?array
    {
        $trimmed = trim($output);
        if (empty($trimmed)) return null;

        // Find first { or [
        $startChar = null;
        $jsonStart = null;
        for ($i = 0; $i < strlen($trimmed); $i++) {
            if ($trimmed[$i] === '{' || $trimmed[$i] === '[') {
                $startChar = $trimmed[$i];
                $jsonStart = $i;
                break;
            }
        }

        if ($jsonStart === null) return null;

        $endChar = $startChar === '{' ? '}' : ']';

        // Find matching closing bracket
        $depth = 0;
        $jsonEnd = null;
        $inString = false;
        $escape = false;
        for ($i = $jsonStart; $i < strlen($trimmed); $i++) {
            $c = $trimmed[$i];
            if ($escape) { $escape = false; continue; }
            if ($c === '\\' && $inString) { $escape = true; continue; }
            if ($c === '"') { $inString = !$inString; continue; }
            if ($inString) continue;
            if ($c === $startChar) $depth++;
            if ($c === $endChar) $depth--;
            if ($depth === 0) { $jsonEnd = $i + 1; break; }
        }

        if ($jsonEnd === null) return null;

        $jsonStr = substr($trimmed, $jsonStart, $jsonEnd - $jsonStart);
        $decoded = json_decode($jsonStr, true);

        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return null;
        }

        // Normalize: if array of objects, return first one
        if (isset($decoded[0]) && is_array($decoded[0])) {
            return $decoded[0];
        }

        return $decoded;
    }

    /**
     * Detect if a WordPress install has a custom login URL.
     *
     * Checks for common plugins that modify the wp-admin URL:
     * - WPS Hide Login (whl_page option)
     * - iThemes Security (itsec-storage → hide-backend)
     * - All In One WP Security (aio_wp_security_configs → rename-login-page)
     *
     * @param SSH2|LocalShellConnection   $connection Active command connection
     * @param int    $installId  WP Toolkit install ID
     * @param string $wpPath     Full path to WordPress install
     * @param string $username   cPanel username
     * @return array{url: string|null, raw: string}
     */
    protected function detectCustomLoginUrl(WhmServer $server, SSH2|LocalShellConnection $connection, int $installId, string $wpPath, string $username): array
    {
        $escapedId = escapeshellarg((string) $installId);
        $escapedPath = escapeshellarg($wpPath);
        $escapedUser = escapeshellarg($username);
        $wptBin = $this->shellBinary($connection, $server);
        $raw = '';

        // Check WPS Hide Login (most common)
        $cmd = "{$wptBin} --wp-cli -instance-id {$escapedId} -- option get whl_page 2>&1";
        $output = trim($connection->exec($cmd));
        $raw .= "whl_page: {$output}\n";

        if ($this->isValidLoginSlug($output)) {
            return ['url' => $output, 'raw' => $raw];
        }

        // Fallback: direct wp-cli
        $cmd = "sudo -u {$escapedUser} wp option get whl_page --path={$escapedPath} 2>&1";
        $output = trim($connection->exec($cmd));
        $raw .= "whl_page (direct): {$output}\n";

        if ($this->isValidLoginSlug($output)) {
            return ['url' => $output, 'raw' => $raw];
        }

        // Check iThemes Security
        $cmd = "sudo -u {$escapedUser} wp option get itsec-storage --format=json --path={$escapedPath} 2>&1";
        $itsecOutput = trim($connection->exec($cmd));
        $raw .= "itsec-storage: " . mb_substr($itsecOutput, 0, 300) . "\n";

        if ($itsecOutput && $this->isValidLoginSlug($itsecOutput, false)) {
            $itsec = json_decode($itsecOutput, true);
            $hideBackend = $itsec['hide-backend']['slug'] ?? null;
            if ($hideBackend && $this->isValidLoginSlug($hideBackend)) {
                return ['url' => $hideBackend, 'raw' => $raw];
            }
        }

        // Check All In One WP Security
        $cmd = "sudo -u {$escapedUser} wp option get aio_wp_security_configs --format=json --path={$escapedPath} 2>&1";
        $aioOutput = trim($connection->exec($cmd));
        $raw .= "aio_wp_security: " . mb_substr($aioOutput, 0, 300) . "\n";

        if ($aioOutput && $this->isValidLoginSlug($aioOutput, false)) {
            $aio = json_decode($aioOutput, true);
            $renamePage = $aio['aiowps_login_page_slug'] ?? null;
            if ($renamePage && $this->isValidLoginSlug($renamePage)) {
                return ['url' => $renamePage, 'raw' => $raw];
            }
        }

        return ['url' => null, 'raw' => $raw];
    }

    /**
     * Check if a string looks like a valid login URL slug (not an error message).
     *
     * A valid slug is short, alphanumeric with hyphens/underscores, and contains
     * no shell error patterns. This prevents error output like "sudo: wp: command
     * not found" from being treated as a URL slug.
     *
     * @param string $value      The value to check
     * @param bool   $checkFormat Whether to also validate slug format (default true)
     * @return bool
     */
    protected function isValidLoginSlug(string $value, bool $checkFormat = true): bool
    {
        if (empty($value)) {
            return false;
        }

        // Reject any output containing error indicators
        $errorPatterns = [
            'error', 'Error', 'ERROR',
            'not found', 'not exist', 'No such',
            'Could not', 'command not found',
            'Permission denied', 'sudo:',
            'Warning:', 'Fatal', 'fatal',
            'undefined', 'Invalid',
            'Cannot', 'unable',
        ];

        foreach ($errorPatterns as $pattern) {
            if (str_contains($value, $pattern)) {
                return false;
            }
        }

        // If checking format, slug must be a simple path segment (alphanumeric, hyphens, underscores)
        if ($checkFormat && !preg_match('/^[a-zA-Z0-9\-_]+$/', $value)) {
            return false;
        }

        return true;
    }

}
