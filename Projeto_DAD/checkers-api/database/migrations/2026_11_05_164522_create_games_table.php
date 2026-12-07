<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->foreignId('player_white_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('player_black_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('mode', ['bot', 'casual', 'competitive', 'tournament'])->default('casual');
            $table->enum('status', ['pending', 'playing', 'finished', 'cancelled'])->default('pending');
            $table->boolean('is_public')->default(true);
            $table->decimal('entry_fee', 10, 2)->default(0);
            $table->boolean('entry_charged')->default(false);
            $table->boolean('is_settled')->default(false);
            $table->foreignId('winner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('end_reason')->nullable();
            $table->unsignedBigInteger('tournament_id')->nullable()->index();
            $table->json('board_state')->nullable();
            $table->json('moves_history')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('games');
    }
};
