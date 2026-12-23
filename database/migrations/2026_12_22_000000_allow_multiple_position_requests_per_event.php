<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A member may now request several positions on one event, one row per
     * position, so the uniqueness moves from (user, event) to
     * (user, event, requested_position).
     */
    public function up(): void
    {
        Schema::table('event_positions', function (Blueprint $table) {
            $table->unique(['user_id', 'event_id', 'requested_position']);
        });

        Schema::table('event_positions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'event_id']);
        });
    }

    /**
     * Rolling back fails if any member has more than one request on an event;
     * remove the extra rows first.
     */
    public function down(): void
    {
        Schema::table('event_positions', function (Blueprint $table) {
            $table->unique(['user_id', 'event_id']);
        });

        Schema::table('event_positions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'event_id', 'requested_position']);
        });
    }
};
