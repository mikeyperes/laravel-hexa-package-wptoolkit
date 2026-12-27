<?php

namespace hexa_package_wptoolkit\Tests\Feature;

use hexa_core\CronManager\Models\CronJob;
use hexa_core\Models\Setting;
use hexa_core\Models\User;
use hexa_package_wptoolkit\Services\ActivePluginCountSchedule;
use Tests\TestCase;

/** The settings page decides whether this app runs the nightly count of active plugins. */
final class ActivePluginCountScheduleTest extends TestCase
{
    private const JOB = ['name' => 'wptoolkit:wptoolkit:check-active-plugin-counts', 'is_enabled' => true];

    /** Prepares Core's people, settings, activity log and scheduled jobs, and signs an administrator in. */
    protected function setUp(): void
    {
        parent::setUp();
        $core = glob(database_path('migrations/*_{users,activity_logs,settings,cron_jobs,cron_job_runs}*.php'), GLOB_BRACE) ?: [];
        $this->artisan('migrate', ['--path' => $core, '--realpath' => true, '--force' => true])->assertExitCode(0);
        Setting::flushRuntimeCache();
        $this->withoutMiddleware();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
    }

    /** Turned on, the count is scheduled at once; turned off, the switch is off again. Each save is in the activity log. */
    public function test_the_switch_schedules_the_count(): void
    {
        $this->assertFalse(ActivePluginCountSchedule::isOn());

        $this->postJson(route('wptoolkit.settings.save'), $this->form(['watch_active_plugins' => true]))->assertOk()->assertJsonPath('settings.watch_active_plugins', true);
        $this->assertTrue(ActivePluginCountSchedule::isOn());
        $this->assertDatabaseHas('cron_jobs', self::JOB);
        $this->assertSame(1, CronJob::query()->count());

        $this->postJson(route('wptoolkit.settings.save'), $this->form(['watch_active_plugins' => false]))->assertOk()->assertJsonPath('settings.watch_active_plugins', false);
        $this->assertFalse(ActivePluginCountSchedule::isOn());
        $this->assertDatabaseHas('activity_logs', ['category' => 'wptoolkit', 'action' => 'settings_saved']);
    }

    /** A page opened before this field existed saves without it, and the switch stays as it was. */
    public function test_a_save_without_the_switch_keeps_it(): void
    {
        Setting::setValue('wptoolkit_active_plugin_monitor_enabled', '1', 'wptoolkit');

        $this->postJson(route('wptoolkit.settings.save'), $this->form())->assertOk();
        $this->assertTrue(ActivePluginCountSchedule::isOn());

        $this->postJson(route('wptoolkit.settings.save'), $this->form(['watch_active_plugins' => 'maybe']))->assertUnprocessable();
        $this->assertTrue(ActivePluginCountSchedule::isOn());
    }

    /**
     * The settings form as the page sends it.
     *
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function form(array $more = []): array
    {
        return ['mode' => 'auto', 'local_hosts' => '', 'local_binary_path' => '', 'remote_binary_path' => '', 'probe_timeout' => 8] + $more;
    }
}
