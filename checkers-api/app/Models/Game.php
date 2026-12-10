<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Game extends Model
{
    protected $fillable = [
        'player_white_id',
        'player_black_id',
        'mode',
        'status',
        'is_public',
        'entry_fee',
        'entry_charged',
        'is_settled',
        'winner_id',
        'end_reason',
        'tournament_id',
        'board_state',
        'moves_history',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'is_public' => 'boolean',
        'entry_fee' => 'float',
        'entry_charged' => 'boolean',
        'is_settled' => 'boolean',
        'board_state' => 'array',
        'moves_history' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function playerWhite(): BelongsTo
    {
        return $this->belongsTo(User::class, 'player_white_id');
    }

    public function playerBlack(): BelongsTo
    {
        return $this->belongsTo(User::class, 'player_black_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_id');
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }
}