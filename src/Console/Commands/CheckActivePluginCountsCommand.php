<?php

namespace hexa_package_wptoolkit\Console\Commands;

use hexa_package_wptoolkit\Services\ActivePluginCountMonitor;
use Illuminate\Console\Command;
use RuntimeException;

/** Runs the same WordPress plugin count check for Cron Manager and operators. */
final class CheckActivePluginCountsCommand extends Command
{
    public const NAME = 'wptoolkit:check-active-plugin-counts';

    protected $signature = self::NAME
        . ' {--server= : Only check this WHM server ID}'
        . ' {--installation= : Only check this WP Toolkit installation ID, with --server}';

    protected $description = 'Check stored WordPress active-plugin counts and alert on a drop from the latest successful count';

    /** Validate the optional target and report both coverage and failures. */
    public function handle(ActivePluginCountMonitor $monitor): int
    {
        $server = $this->option('server');
        $installation = $this->option('installation');
        if (($server !== null && ! $this->validId($server))
            || ($installation !== null && ($server === null || ! $this->validId($installation)))) {
            $this->error('Use positive integers for IDs and pass --server with --installation.');

            return self::INVALID;
        }

        try {
            $result = $monitor->run($server === null ? null : (int) $server, $installation === null ? null : (int) $installation);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line("Observation date: {$result['sample_date']} EST");
        foreach ($result['servers'] as $name => $coverage) {
            $this->line("{$name}: {$coverage['checked']} checked, {$coverage['compared']} compared with a baseline from the previous seven days.");
        }
        $this->line("Active-plugin drops alerted: {$result['alerts']}.");
        foreach ($result['errors'] as $error) {
            $this->warn($error);
        }

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /** Reject missing, non-numeric, or out-of-range IDs before resolving a server. */
    private function validId(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false;
    }
}
