<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A null requested_position marks an assignment staff made by hand, for a
     * controller who never asked for that position.
     */
    public function up(): void
    {
        Schema::table('event_positions', function (Blueprint $table) {
            $table->string('requested_position')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('event_positions')
            ->whereNull('requested_position')
            ->update(['requested_position' => DB::raw('assigned_position')]);

        Schema::table('event_positions', function (Blueprint $table) {
            $table->string('requested_position')->nullable(false)->change();
        });
    }
};
