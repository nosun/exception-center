<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('exception_events', function (Blueprint $table): void {
            $table->char('payload_hash', 64)->nullable();
            $table->unsignedBigInteger('group_id')->nullable();
            $table->dateTime('aggregated_at', 6)->nullable();
            $table->index(['aggregated_at', 'id'], 'exception_events_pending_idx');
        });
        // A persistent scope row serializes creation of an active group even when none exists yet.
        Schema::create('exception_group_scopes', function (Blueprint $table): void {
            $table->char('scope_key', 64)->primary();
        });
        Schema::create('exception_center_state', function (Blueprint $table): void {
            $table->string('name', 64)->primary();
            $table->text('value');
        });
        if (DB::table('exception_groups')->exists()) {
            DB::table('exception_center_state')->insert(['name' => 'legacy_aggregation_requires_review', 'value' => '1']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exception_center_state');
        Schema::dropIfExists('exception_group_scopes');
        Schema::table('exception_events', function (Blueprint $table): void {
            $table->dropIndex('exception_events_pending_idx');
            $table->dropColumn(['payload_hash', 'group_id', 'aggregated_at']);
        });
    }
};
