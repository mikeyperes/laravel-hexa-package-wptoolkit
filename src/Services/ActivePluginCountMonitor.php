<?php

namespace hexa_package_wptoolkit\Services;

use hexa_core\Models\Setting;
use hexa_core\Services\EmailService;
use hexa_package_whm\Models\WhmServer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Detects daily losses from the stored WordPress activation list. */
final class ActivePluginCountMonitor
{
    private const TABLE = 'wptoolkit_active_plugin_counts';
    private const READ_TIMEOUT_SECONDS = 20;
    private const MINIMUM_PLUGIN_DROP = 5;
    private const BASELINE_DAYS = 7;

    /** Reuse the installation inventory and system mail transport. */
    public function __construct(
        private readonly WpToolkitService $toolkit,
        private readonly EmailService $mail,
    ) {}

    /** Collect daily counts and email one digest for newly detected drops. */
    public function run(?int $serverId = null, ?int $installationId = null): array
    {
        // The schedule and an operator's manual run share the same lock.
        $result = Cache::lock('wptoolkit:active-plugin-count-monitor', 21600)->get(
            fn () => $this->collect($serverId, $installationId),
        );

        if ($result === false) {
            throw new RuntimeException('The plugin count check is already running.');
        }

        return $result;
    }

    /** Check the active WHM fleet and retain daily counts for the comparison window. */
    private function collect(?int $serverId, ?int $installationId): array
    {
        $now = Carbon::now('-05:00');
        $today = $now->toDateString();
        $windowStart = $now->copy()->subDays(self::BASELINE_DAYS)->toDateString();
        $servers = WhmServer::query()->where('is_active', true)
            ->when($serverId !== null, fn ($query) => $query->whereKey($serverId))
            ->orderBy('id')->get();
        $result = ['sample_date' => $today, 'servers' => [], 'errors' => [], 'alerts' => 0];
        $drops = [];

        if ($servers->isEmpty()) {
            $result['errors'][] = 'No active WHM servers matched.';
        }

        foreach ($servers as $server) {
            $result['servers'][$server->name] = ['checked' => 0, 'compared' => 0];
            try {
                $inventory = $this->toolkit->getAllInstalls($server);
            } catch (Throwable $exception) {
                $result['errors'][] = "{$server->name}: WordPress inventory read failed (" . $exception::class . ').';
                continue;
            }
            if (! ($inventory['success'] ?? false) || empty($inventory['installs'])) {
                $result['errors'][] = "{$server->name}: WordPress inventory was unavailable or empty.";
                continue;
            }

            $samples = DB::table(self::TABLE)->where('server_id', $server->getKey());
            // Summary: Each installation uses its latest successful count in the last seven days.
            // Issue: A failed scan yesterday hid drops on sites with an older successful count.
            // Solution: Skip missing days and pick each site's newest prior sample within the window.
            $previous = (clone $samples)->where('observed_on', '>=', $windowStart)->where('observed_on', '<', $today)
                ->orderByDesc('observed_on')->get(['installation_id', 'active_count', 'observed_on'])
                ->unique('installation_id')->keyBy('installation_id');
            $notified = (clone $samples)->where('observed_on', $today)->whereNotNull('alerted_at')->pluck('installation_id')->flip();
            $matched = false;

            foreach ($inventory['installs'] as $site) {
                $id = (int) ($site['id'] ?? 0);
                if ($installationId !== null && $installationId !== $id) {
                    continue;
                }
                $matched = true;
                $url = parse_url((string) ($site['url'] ?? '')) ?: [];
                $label = ($url['host'] ?? 'Unknown site') . rtrim($url['path'] ?? '', '/');
                try {
                    if ($id <= 0) {
                        throw new RuntimeException('WP Toolkit returned an invalid installation ID.');
                    }
                    $count = $this->readCount($server, $id);
                } catch (RuntimeException $exception) {
                    $result['errors'][] = "{$server->name} #{$id} {$label}: " . $exception->getMessage();
                    continue;
                } catch (Throwable $exception) {
                    $result['errors'][] = "{$server->name} #{$id} {$label}: plugin count read failed (" . $exception::class . ').';
                    continue;
                }

                $key = ['server_id' => $server->getKey(), 'installation_id' => $id, 'observed_on' => $today];
                DB::table(self::TABLE)->upsert([$key + ['active_count' => $count]], array_keys($key), ['active_count']);
                $result['servers'][$server->name]['checked']++;

                if (! $previous->has($id)) {
                    continue;
                }

                $result['servers'][$server->name]['compared']++;
                $baseline = $previous->get($id);
                $priorCount = (int) $baseline->active_count;
                $drop = $priorCount - $count;
                if (! $notified->has($id) && ($drop >= self::MINIMUM_PLUGIN_DROP || $drop * 2 > $priorCount)) {
                    $drops[] = [
                        'key' => $key, 'label' => $label, 'server' => $server->name,
                        'before' => $priorCount, 'after' => $count, 'baseline_date' => $baseline->observed_on,
                    ];
                }
            }

            if (! $matched) {
                $result['errors'][] = "{$server->name}: installation #{$installationId} was absent from WP Toolkit.";
            }
        }

        if ($drops !== []) {
            if ($this->sendAlert($today, $drops)) {
                foreach ($drops as $drop) {
                    DB::table(self::TABLE)->where($drop['key'])->update(['alerted_at' => Carbon::now('UTC')]);
                }
                $result['alerts'] = count($drops);
            } else {
                $result['errors'][] = 'The active-plugin drop alert could not be delivered through system email.';
            }
        }

        DB::table(self::TABLE)->where('observed_on', '<', $windowStart)->delete();

        return $result;
    }

    /** Read the persisted list using WP-CLI commands that run before WordPress loads. */
    private function readCount(WhmServer $server, int $installationId): int
    {
        $flags = ' --skip-plugins --skip-themes --skip-packages';
        $prefix = $this->toolkit->wpCliRaw($server, $installationId, 'config get table_prefix --type=variable' . $flags, self::READ_TIMEOUT_SECONDS);
        $tablePrefix = trim((string) ($prefix['stdout'] ?? ''));
        if (! ($prefix['success'] ?? false) || ! preg_match('/\A[A-Za-z0-9_]+\z/', $tablePrefix)) {
            throw new RuntimeException('Could not read a valid WordPress options table prefix.');
        }

        // HEX keeps the serialized data on one line even if a stored path contains whitespace.
        $query = sprintf("SELECT HEX(option_value) FROM %soptions WHERE option_name = 'active_plugins'", $tablePrefix);
        $read = $this->toolkit->wpCliRaw(
            $server,
            $installationId,
            'db query ' . escapeshellarg($query) . ' --skip-column-names --batch --raw' . $flags,
            self::READ_TIMEOUT_SECONDS,
        );
        $hex = trim((string) ($read['stdout'] ?? ''));
        if (! ($read['success'] ?? false) || ! ctype_xdigit($hex) || strlen($hex) % 2 !== 0) {
            throw new RuntimeException('Could not read WordPress’s stored active-plugin list.');
        }

        $active = @unserialize(hex2bin($hex), ['allowed_classes' => false, 'max_depth' => 2]);
        if (! is_array($active) || ! array_is_list($active) || count(array_filter($active, 'is_string')) !== count($active)) {
            throw new RuntimeException('WordPress returned an invalid active-plugin list.');
        }

        return count($active);
    }

    /** Send the digest through the existing system email recipients and transport. */
    private function sendAlert(string $date, array $drops): bool
    {
        $recipients = Setting::normalizeEmailList((string) Setting::getValue('system_email_recipients', ''));
        $to = $recipients === '' ? (string) config('hws.admin_email', '') : $recipients;
        if ($to === '') {
            return false;
        }

        [$first, $cc] = array_pad(explode(', ', $to, 2), 2, null);
        $lines = array_map(static fn (array $drop) => sprintf(
            '<li>%s (server %s, installation #%d): %d to %d active plugins (baseline %s EST)</li>',
            e($drop['label']),
            e($drop['server']),
            $drop['key']['installation_id'],
            $drop['before'],
            $drop['after'],
            e($drop['baseline_date']),
        ), $drops);
        $delivery = $this->mail->send(
            to: $first,
            subject: "WordPress active-plugin count dropped on {$date}",
            body: '<p>WordPress installations with a sudden drop since their last successful check:</p><ul>' . implode('', $lines) . '</ul>',
            cc: $cc,
            context: 'wptoolkit_active_plugin_drop',
        );

        return $delivery['success'] ?? false;
    }
}
