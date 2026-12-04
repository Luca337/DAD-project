<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tournaments', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('entry_fee', 10, 2)->default(20);
            $table->unsignedInteger('max_players')->default(4);
            $table->decimal('prize_pool', 10, 2)->default(0);
            $table->enum('status', ['open', 'in_progress', 'completed', 'cancelled'])->default('open');
            $table->foreignId('winner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('bracket_data')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tournaments');
    }
};