<?php

namespace hexa_package_wptoolkit\Services;

use hexa_core\CronManager\Services\CronManagerService;
use hexa_core\Models\Setting;
use hexa_package_wptoolkit\Console\Commands\CheckActivePluginCountsCommand;

/** Whether this app runs the nightly count of active plugins: one switch of the settings page. One app watches for all of them. */
final class ActivePluginCountSchedule
{
    private const SETTING = 'wptoolkit_active_plugin_monitor_enabled';

    /** Whether this app runs the count. */
    public static function isOn(): bool
    {
        return (string) Setting::getValue(self::SETTING, '0') === '1';
    }

    /** Save the switch. Turned on, the count is on Core's list of scheduled jobs at once; turned off, Core no longer runs it. */
    public static function save(bool $on): void
    {
        $was = self::isOn();
        Setting::setValue(self::SETTING, $on ? '1' : '0', 'wptoolkit');

        if ($on && ! $was) {
            // Core stores declared jobs only when an app is updated. A manager of its own stores this one job now and no other package's.
            $manager = app()->build(CronManagerService::class);
            self::declare($manager);
            $manager->synchronizeRegistrations();
        }
    }

    /** Name the count to Core's scheduled jobs. */
    public static function declare(CronManagerService $manager): void
    {
        $manager->register(
            'wptoolkit',
            CheckActivePluginCountsCommand::NAME,
            '0 8 * * *',
            'Check WordPress active-plugin counts at 03:00 EST and alert on a sudden drop.',
        );
    }
}
