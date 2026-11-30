<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Store one successful activation count per installation and observation date. */
return new class extends Migration
{
    /** Create the snapshots table and the per-installation daily key. */
    public function up(): void
    {
        Schema::create('wptoolkit_active_plugin_counts', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('installation_id');
            $table->date('observed_on')->index();
            $table->unsignedInteger('active_count');
            $table->timestamp('alerted_at')->nullable();
            $table->primary(['server_id', 'installation_id', 'observed_on'], 'wptoolkit_plugin_counts_daily');
        });
    }

    /** Remove the monitoring snapshots when this migration is rolled back. */
    public function down(): void
    {
        Schema::dropIfExists('wptoolkit_active_plugin_counts');
    }
};
