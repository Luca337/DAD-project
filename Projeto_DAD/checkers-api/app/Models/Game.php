<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Game extends Model
{
    use HasFactory;

    public const MODES = ['bot', 'casual', 'competitive', 'tournament'];
    public const STATUSES = ['pending', 'playing', 'finished', 'cancelled'];
    public const END_REASONS = [
        'victory',
        'capture_all',
        'blocked',
        'resignation',
        'timeout',
        'forfeit',
        'draw',
        'agreement',
        'insufficient_material',
        'threefold_repetition',
        'twenty_move_rule',
        'twelve_move_rule',
        'cancelled',
    ];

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

    /**
     * Generates the standard 8x8 Portuguese Checkers initial board state.
     * White moves first; pieces occupy the 32 dark squares (row + col) % 2 === 1.
     */
    public static function initialBoardState(): array
    {
        $board = array_fill(0, 8, array_fill(0, 8, null));

        for ($row = 0; $row < 8; $row++) {
            for ($col = 0; $col < 8; $col++) {
                if (($row + $col) % 2 === 1) {
                    if ($row < 3) {
                        $board[$row][$col] = 'b'; // Black pawn
                    } elseif ($row > 4) {
                        $board[$row][$col] = 'w'; // White pawn
                    }
                }
            }
        }

        return [
            'turn' => 'white',
            'grid' => $board,
            'moves_without_capture_or_pawn' => 0,
        ];
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('is_public', true)
                ->orWhereIn('mode', ['competitive', 'tournament']);
        });
    }

    public function isParticipant(int $userId): bool
    {
        return $this->player_white_id === $userId || $this->player_black_id === $userId;
    }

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

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }
}
