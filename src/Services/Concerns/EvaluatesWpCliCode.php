<?php

namespace hexa_package_wptoolkit\Services\Concerns;

use hexa_package_whm\Models\WhmServer;
use hexa_package_wptoolkit\Support\LocalShellConnection;
use hexa_package_wptoolkit\Support\PersistentState;
use phpseclib3\Net\SSH2;

trait EvaluatesWpCliCode
{
    private const WP_IMPORT_IMAGE_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/svg+xml' => 'svg',
        'image/avif' => 'avif',
    ];

    public function wpCliEval(\hexa_package_whm\Models\WhmServer $server, int $installId, string $php, ?int $timeout = null): array
    {
        $ssh = $this->getConnection($server);
        if (!$ssh['success']) {
            return ['success' => false, 'stdout' => '', 'message' => $ssh['error'] ?? 'SSH connection failed'];
        }

        $connection = $ssh['connection'];
        $wpCliBase = $this->wpCliBaseCommand($server, $connection, $installId);
        $b64 = base64_encode($php);
        $cmd = 'CODE=$(printf %s ' . escapeshellarg($b64) . ' | base64 -d) && '
            . $wpCliBase . ' eval "$CODE" 2>&1';
        $previousTimeout = $this->commandTimeoutSeconds();
        if ($timeout !== null && method_exists($connection, 'setTimeout')) {
            $connection->setTimeout(max(10, $timeout));
        }

        try {
            $result = $this->runCommandWithExitCode($connection, $cmd);
        } finally {
            if ($timeout !== null && method_exists($connection, 'setTimeout')) {
                $connection->setTimeout($previousTimeout);
            }
        }

        $out = trim((string) ($result['clean_output'] ?: $result['raw_output']));
        $success = (int) ($result['exit_code'] ?? 1) === 0
            && !$this->isCommandRefusalOutput($out);

        return [
            'success' => $success,
            'stdout' => $out,
            'exit_code' => (int) ($result['exit_code'] ?? 1),
            'message' => $success
                ? 'wp-cli eval executed.'
                : 'wp-cli eval failed: ' . \Illuminate\Support\Str::limit($out !== '' ? $out : 'unknown error', 300),
        ];
    }

    /**
     * Run PHP through the site's native wp binary at the resolved install path.
     *
     * The WP Toolkit wrapper is fast and stable for most operations, but some
     * plugin commands/hooks are only registered in a normal wp-cli bootstrap.
     */
    public function wpCliEvalWithPlugins(\hexa_package_whm\Models\WhmServer $server, int $installId, string $php, int $timeout = 120): array
    {
        $ssh = $this->getConnection($server);
        if (!$ssh['success']) {
            return ['success' => false, 'stdout' => '', 'message' => $ssh['error'] ?? 'SSH connection failed'];
        }

        $connection = $ssh['connection'];
        $native = $this->resolveNativeWpCli($server, $connection, $installId);
        if (!($native['success'] ?? false)) {
            return ['success' => false, 'stdout' => '', 'message' => (string) $native['message']];
        }
        $installPath = (string) $native['install_path'];
        $wpBinary = (string) $native['wp_binary'];
        $nativeCommand = (string) $native['command'];

        $previousTimeout = $this->commandTimeoutSeconds();
        $previousOverride = $this->commandTimeoutOverride;
        $this->commandTimeoutOverride = max(10, $timeout);
        if (method_exists($connection, 'setTimeout')) {
            $connection->setTimeout(max(10, $timeout));
        }

        try {
            $b64 = base64_encode($php);
            $cmd = 'CODE=$(printf %s ' . escapeshellarg($b64) . ' | base64 -d) && '
                . $nativeCommand . ' eval "$CODE" 2>&1';
            $result = $this->runCommandWithExitCode($connection, $cmd);
        } finally {
            $this->commandTimeoutOverride = $previousOverride;
            if (method_exists($connection, 'setTimeout')) {
                $connection->setTimeout($previousTimeout);
            }
        }

        $stdout = trim((string) ($result['clean_output'] ?: $result['raw_output']));
        $success = (int) ($result['exit_code'] ?? 1) === 0
            && !$this->isCommandRefusalOutput($stdout);
        if (!$success && $this->nativeWpCliTargetMissing((int) ($result['exit_code'] ?? 1), $stdout)) {
            // The cached command no longer reaches WordPress (moved install,
            // changed owner or interpreter). Resolve it again next time.
            $this->forgetNativeWpCli($server, $installId);
        }

        return [
            'success' => $success,
            'stdout' => $stdout,
            'message' => $success ? 'Direct wp-cli eval completed.' : 'Direct wp-cli eval failed: ' . \Illuminate\Support\Str::limit($stdout ?: 'unknown error', 300),
            'exit_code' => $result['exit_code'] ?? null,
            'wp_binary' => $wpBinary,
            'install_path' => $installPath,
        ];
    }

    protected function directWpCliCommand(SSH2|LocalShellConnection $connection, string $wpBinary, string $installPath): ?string
    {
        $identity = $this->runCommandWithExitCode($connection, 'id -u');
        $uid = trim((string) ($identity['clean_output'] ?: $identity['raw_output']));
        if ((int) ($identity['exit_code'] ?? 1) !== 0 || !ctype_digit($uid)) {
            return null;
        }

        // CRITICAL - see BUGLOG.md WPTOOLKIT-LOCAL-006. A login shell may
        // resolve php to CGI. Probe the local PHP installation's CLI sibling
        // before PATH, and use the verified binary even without a user switch.
        $candidates = $connection instanceof LocalShellConnection
            ? array_values(array_unique(array_filter([
                PHP_SAPI === 'cli' ? PHP_BINARY : null,
                PHP_BINDIR . '/php',
                'php',
            ])))
            : ['php'];
        $phpBinary = null;
        foreach ($candidates as $candidate) {
            $phpResult = $this->runCommandWithExitCode(
                $connection,
                escapeshellarg($candidate) . ' -r ' . escapeshellarg('if (PHP_SAPI === "cli") { echo PHP_BINARY; } else { exit(1); }')
            );
            $resolved = trim((string) ($phpResult['clean_output'] ?: $phpResult['raw_output']));
            if (($phpResult['exit_code'] ?? 1) === 0 && str_starts_with($resolved, '/') && !preg_match('/[\r\n]/', $resolved)) {
                $phpBinary = $resolved;
                break;
            }
        }
        if ($phpBinary === null) {
            return null;
        }

        $command = escapeshellarg($phpBinary) . ' ' . escapeshellarg($wpBinary) . ' --path=' . escapeshellarg($installPath);
        if ($uid !== '0') {
            return $command;
        }

        // Root-owned temporary files make WordPress select FTP during plugin
        // bootstrap. Use the installation owner without altering FS_METHOD.
        $ownerResult = $this->runCommandWithExitCode($connection, 'stat -c %U -- ' . escapeshellarg(rtrim($installPath, '/') . '/wp-includes/version.php'));
        $owner = trim((string) ($ownerResult['clean_output'] ?: $ownerResult['raw_output']));
        if ((int) ($ownerResult['exit_code'] ?? 1) !== 0 || !preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*[$]?$/D', $owner) || $owner === 'UNKNOWN') {
            return null;
        }
        if ($owner === 'root') {
            return $command . ' --allow-root';
        }

        return 'sudo -n -u ' . escapeshellarg($owner) . ' -- ' . $command;
    }

    protected function resolveDirectWpCliBinary(SSH2|LocalShellConnection $connection): string
    {
        $candidates = ['wp', '/usr/local/bin/wp', '/usr/bin/wp', '/opt/cpanel/composer/bin/wp'];
        foreach ($candidates as $candidate) {
            $check = $candidate === 'wp'
                ? 'command -v wp 2>/dev/null'
                : 'test -x ' . escapeshellarg($candidate) . ' && printf %s ' . escapeshellarg($candidate);
            $result = $this->runCommandWithExitCode($connection, $check);
            if ((int) ($result['exit_code'] ?? 1) !== 0) {
                continue;
            }
            $path = trim((string) ($result['clean_output'] ?: $result['raw_output']));
            $path = strtok($path, "\r\n") ?: '';
            if ($path !== '') {
                return $path;
            }
        }

        return '';
    }

    /**
     * Return normalized WordPress media-library rows for picker UIs.
     *
     * This is the shared abstraction for app/package media selectors. It runs
     * one WP bootstrap, returns thumbnails first, and includes pagination.
     */
    protected function wpCliUpdatePostEvalPhp(int $postId, array $postData): string
    {
        $payload = [];
        foreach (['title', 'content', 'status', 'excerpt', 'date', 'author', 'slug', 'post_name', 'featured_media', 'categories', 'tags'] as $field) {
            if (array_key_exists($field, $postData)) {
                $payload[$field] = $postData[$field];
            }
        }

        return '$postId=' . $postId . ';'
            . '$payload=' . var_export($payload, true) . ';'
            . '$post=["ID"=>$postId];'
            . 'foreach (["title"=>"post_title","content"=>"post_content","status"=>"post_status","excerpt"=>"post_excerpt","date"=>"post_date","author"=>"post_author"] as $src=>$dest) { if (array_key_exists($src,$payload) && $payload[$src] !== null && $payload[$src] !== "") { $post[$dest]=(string) $payload[$src]; } }'
            . 'if (array_key_exists("slug",$payload) && trim((string)$payload["slug"]) !== "") { $post["post_name"]=(string) $payload["slug"]; } elseif (array_key_exists("post_name",$payload) && trim((string)$payload["post_name"]) !== "") { $post["post_name"]=(string) $payload["post_name"]; }'
            . '$result=wp_update_post($post,true);'
            . 'if (is_wp_error($result)) { echo "HEXA_POST_UPDATE:" . wp_json_encode(["success"=>false,"message"=>$result->get_error_message()]); return; }'
            . 'if (!empty($payload["categories"]) && is_array($payload["categories"])) { wp_set_post_terms($postId, array_values(array_filter(array_map("intval", $payload["categories"]))), "category", false); }'
            . 'if (!empty($payload["tags"]) && is_array($payload["tags"])) { wp_set_post_terms($postId, array_values(array_filter(array_map("intval", $payload["tags"]))), "post_tag", false); }'
            . 'if (array_key_exists("featured_media",$payload)) { $featured=(int)$payload["featured_media"]; if ($featured > 0) { update_post_meta($postId,"_thumbnail_id",$featured); } else { delete_post_meta($postId,"_thumbnail_id"); } }'
            . 'clean_post_cache($postId);'
            . '$postObj=get_post($postId);'
            . 'echo "HEXA_POST_UPDATE:" . wp_json_encode(["success"=>true,"message"=>"Post updated (ID: " . $postId . ")","data"=>["post_id"=>$postId,"post_url"=>get_permalink($postId),"post_status"=>get_post_status($postId),"post_title"=>$postObj ? (string) $postObj->post_title : "","post_date"=>$postObj ? (string) $postObj->post_date : null]]);';
    }

    protected function wpCliUpdatePostViaPluginEval(WhmServer $server, int $installId, int $postId, array $postData): array
    {
        $result = $this->wpCliEvalWithPlugins($server, $installId, $this->wpCliUpdatePostEvalPhp($postId, $postData), 120);
        if (!($result['success'] ?? false)) {
            return ['success' => false, 'message' => (string) ($result['message'] ?? 'Plugin-loaded eval update failed.')];
        }

        $decoded = $this->decodeWpCliPostUpdateMarker((string) ($result['stdout'] ?? ''));
        if (!($decoded['success'] ?? false)) {
            $decoded['message'] = 'Plugin-loaded eval update failed: ' . (string) ($decoded['message'] ?? 'unknown error');
        }

        return $decoded;
    }

    protected function wpCliUpdatePostViaEval(SSH2|LocalShellConnection $connection, string $wpCliBase, int $postId, array $postData): array
    {
        $encoded = base64_encode($this->wpCliUpdatePostEvalPhp($postId, $postData));
        $cmd = "CODE=$(printf %s " . escapeshellarg($encoded) . " | base64 -d) && {$wpCliBase} eval \"\$CODE\" 2>&1";
        $result = $this->runCommandWithExitCode($connection, $cmd);

        return $this->decodeWpCliPostUpdateMarker((string) ($result['raw_output'] ?? ''));
    }

    protected function decodeWpCliPostUpdateMarker(string $raw): array
    {
        $marker = 'HEXA_POST_UPDATE:';
        $position = strrpos($raw, $marker);
        if ($position === false) {
            return ['success' => false, 'message' => 'Post update eval returned no marker: ' . \Illuminate\Support\Str::limit($raw ?: 'no output', 300)];
        }

        $decoded = json_decode(trim(substr($raw, $position + strlen($marker))), true);
        if (!is_array($decoded)) {
            return ['success' => false, 'message' => 'Post update eval returned invalid JSON.'];
        }

        return $decoded;
    }

    protected function normalizeStagedImageForWpImport(SSH2|LocalShellConnection $connection, string $tmpDir, string $tmpFile, string $targetFilename, bool $useLocalFilesystem = false): array
    {
        $command = "file -b --mime-type " . escapeshellarg($tmpFile) . " 2>/dev/null || true";
        $mimeOutput = trim($this->execWithConnection($connection, $useLocalFilesystem ? $this->localFilesystemCommand($connection, $command) : $command));
        $mime = strtolower(trim((string) (preg_split('/\R/', $mimeOutput)[0] ?? '')));
        $allowed = self::WP_IMPORT_IMAGE_EXTENSIONS;

        if (!isset($allowed[$mime])) {
            $detected = $mime !== '' ? $mime : 'unknown';
            return ['success' => false, 'message' => 'Downloaded file is not an allowed WordPress image (detected ' . $detected . '). Use a direct image URL, not a preview page URL.'];
        }

        $extension = $allowed[$mime];
        $currentExtension = strtolower((string) pathinfo($targetFilename, PATHINFO_EXTENSION));
        $equivalentJpeg = in_array($currentExtension, ['jpg', 'jpeg'], true) && in_array($extension, ['jpg', 'jpeg'], true);
        if ($currentExtension === $extension || $equivalentJpeg) {
            return ['success' => true, 'path' => $tmpFile, 'filename' => $targetFilename, 'mime' => $mime, 'extension' => $extension];
        }

        $base = (string) pathinfo($targetFilename, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $base), '.-_');
        if ($base === '') {
            $base = 'hexa-upload-' . uniqid();
        }

        $normalizedFilename = $base . '.' . $extension;
        $normalizedPath = rtrim($tmpDir, '/') . '/' . $normalizedFilename;
        $moveCommand = 'mv -f ' . escapeshellarg($tmpFile) . ' ' . escapeshellarg($normalizedPath) . ' && chmod 644 ' . escapeshellarg($normalizedPath) . ' 2>&1';
        $move = $this->runCommandWithExitCode($connection, $useLocalFilesystem ? $this->localFilesystemCommand($connection, $moveCommand) : $moveCommand);
        if (($move['exit_code'] ?? 1) !== 0) {
            $cleanOutput = (string) (($move['clean_output'] ?? '') ?: ($move['raw_output'] ?? ''));
            return ['success' => false, 'message' => 'Could not normalize imported image extension: ' . \Illuminate\Support\Str::limit($cleanOutput ?: 'move failed', 300)];
        }

        return ['success' => true, 'path' => $normalizedPath, 'filename' => $normalizedFilename, 'mime' => $mime, 'extension' => $extension];
    }

    protected function stageGdImageEditorRequire(SSH2|LocalShellConnection $connection, string $tmpDir): string
    {
        $requireFile = rtrim($tmpDir, "/") . "/hexa-force-gd-editor.php";
        $php = "<?php if (class_exists(\"WP_CLI\")) { WP_CLI::add_hook(\"after_wp_load\", static function () { add_filter(\"wp_image_editors\", static function () { return [\"WP_Image_Editor_GD\"]; }, 999); }); }";
        $command = "printf %s " . escapeshellarg($php)
            . " > " . escapeshellarg($requireFile)
            . " && chmod 644 " . escapeshellarg($requireFile)
            . " 2>&1";
        $result = $this->runCommandWithExitCode($connection, $this->localFilesystemCommand($connection, $command));

        return (($result["exit_code"] ?? 1) === 0) ? $requireFile : "";
    }


    // === localFilesystemCommand ===
    protected function localFilesystemCommand(SSH2|LocalShellConnection $connection, string $command): string
    {
        if ($connection instanceof LocalShellConnection && !$connection->runsPrivileged() && $this->currentRuntimeUser() !== "root" && $this->localPrivilegeBridgeUsable()) {
            return "sudo -n /usr/local/bin/hexa-wp-local-fs " . escapeshellarg(base64_encode($command));
        }

        return $command;
    }

    /**
     * Resolve the native wp-cli command for one installation.
     *
     * Resolution runs up to eight shell commands (install path, wp binary,
     * runtime user, owner and CLI interpreter) that used to repeat on every
     * evaluation. The resolved command is kept between requests and dropped as
     * soon as it stops reaching WordPress. See BUGLOG.md JOURNALIST-BUG-001.
     *
     * @return array{success: bool, message: string, command?: string, wp_binary?: string, install_path?: string}
     */
    protected function resolveNativeWpCli(\hexa_package_whm\Models\WhmServer $server, SSH2|LocalShellConnection $connection, int $installId): array
    {
        $cacheKey = $this->nativeWpCliCacheKey($server, $installId);
        $cached = PersistentState::get($cacheKey);
        if (is_array($cached) && !empty($cached['command']) && !empty($cached['install_path']) && !empty($cached['wp_binary'])) {
            return ['success' => true, 'message' => 'Native wp-cli command resolved from cache.'] + $cached;
        }

        $installPath = $this->resolveInstallPath($server, $connection, $installId);
        if (!$installPath) {
            return ['success' => false, 'message' => 'Unable to resolve WordPress install path for direct wp-cli eval.'];
        }

        $wpBinary = $this->resolveDirectWpCliBinary($connection);
        if ($wpBinary === '') {
            return ['success' => false, 'message' => 'Unable to locate a native wp-cli binary on the target server.'];
        }

        $command = $this->directWpCliCommand($connection, $wpBinary, $installPath);
        if ($command === null) {
            return ['success' => false, 'message' => 'Unable to resolve the installation owner or CLI PHP binary for native wp-cli.'];
        }

        $resolved = ['command' => $command, 'wp_binary' => $wpBinary, 'install_path' => $installPath];
        PersistentState::put($cacheKey, $resolved, 21600);

        return ['success' => true, 'message' => 'Native wp-cli command resolved.'] + $resolved;
    }

    protected function forgetNativeWpCli(\hexa_package_whm\Models\WhmServer $server, int $installId): void
    {
        PersistentState::forget($this->nativeWpCliCacheKey($server, $installId));
        $this->forgetInstallPath($server, $installId);
    }

    protected function nativeWpCliCacheKey(\hexa_package_whm\Models\WhmServer $server, int $installId): string
    {
        return 'wptoolkit:native-wp-cli:cli-v2:' . $server->id . ':' . $server->hostname . ':' . $installId;
    }

    /**
     * True only when the command could not start WordPress at all, so a failed
     * WordPress operation is never mistaken for a stale cached command.
     */
    protected function nativeWpCliTargetMissing(int $exitCode, string $output): bool
    {
        if (in_array($exitCode, [126, 127], true)) {
            return true;
        }

        $output = strtolower($output);
        foreach (['does not seem to be a wordpress installation', 'no such file or directory', 'unknown user', 'sudo: a password is required', 'sudo: unknown user'] as $marker) {
            if (str_contains($output, $marker)) {
                return true;
            }
        }

        return false;
    }
}
