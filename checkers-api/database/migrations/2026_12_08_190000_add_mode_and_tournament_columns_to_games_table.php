<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('games', function (Blueprint $table) {
            if (!Schema::hasColumn('games', 'mode')) {
                $table->string('mode')->default('casual')->after('player_black_id');
            }
            if (!Schema::hasColumn('games', 'is_public')) {
                $table->boolean('is_public')->default(true)->after('status');
            }
            if (!Schema::hasColumn('games', 'entry_fee')) {
                $table->decimal('entry_fee', 10, 2)->default(0)->after('is_public');
            }
            if (!Schema::hasColumn('games', 'entry_charged')) {
                $table->boolean('entry_charged')->default(false)->after('entry_fee');
            }
            if (!Schema::hasColumn('games', 'is_settled')) {
                $table->boolean('is_settled')->default(false)->after('entry_charged');
            }
            if (!Schema::hasColumn('games', 'end_reason')) {
                $table->string('end_reason')->nullable()->after('winner_id');
            }
            if (!Schema::hasColumn('games', 'tournament_id')) {
                $table->unsignedBigInteger('tournament_id')->nullable()->after('end_reason');
            }
            if (!Schema::hasColumn('games', 'board_state')) {
                $table->json('board_state')->nullable()->after('tournament_id');
            }
            if (!Schema::hasColumn('games', 'started_at')) {
                $table->timestamp('started_at')->nullable()->after('moves_history');
            }
            if (!Schema::hasColumn('games', 'finished_at')) {
                $table->timestamp('finished_at')->nullable()->after('started_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('games', function (Blueprint $table) {
            $cols = array_filter([
                'mode', 'is_public', 'entry_fee', 'entry_charged', 'is_settled',
                'end_reason', 'tournament_id', 'board_state', 'started_at', 'finished_at',
            ], fn ($col) => Schema::hasColumn('games', $col));

            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};