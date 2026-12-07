<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tournament extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'entry_fee',
        'max_players',
        'prize_pool',
        'status',
        'winner_id',
        'bracket_data',
        'starts_at',
    ];

    protected $casts = [
        'entry_fee' => 'float',
        'max_players' => 'integer',
        'prize_pool' => 'float',
        'bracket_data' => 'array',
        'starts_at' => 'datetime',
    ];

    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tournament_participants')
            ->withPivot(['seed', 'status'])
            ->withTimestamps();
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'winner_id');
    }

    public function games(): HasMany
    {
        return $this->hasMany(Game::class);
    }
}