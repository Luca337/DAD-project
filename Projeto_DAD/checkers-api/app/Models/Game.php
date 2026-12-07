<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Game extends Model
{
    protected $fillable = [
        'player_white_id',
        'player_black_id',
        'status',
        'winner_id',
        'moves_history',
    ];

    protected $casts = [
        'moves_history' => 'array',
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
}