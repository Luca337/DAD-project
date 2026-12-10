<?php

namespace App\Services;

use App\Models\User;

class EloService
{
    private const K_FACTOR = 32;
    private const MIN_RATING = 0;

    public function calculate(int $ratingA, int $ratingB, float $scoreA): array
    {
        $expectedA = 1 / (1 + pow(10, ($ratingB - $ratingA) / 400));
        $expectedB = 1 - $expectedA;
        $scoreB = 1.0 - $scoreA;

        $deltaA = (int) round(self::K_FACTOR * ($scoreA - $expectedA));
        $deltaB = (int) round(self::K_FACTOR * ($scoreB - $expectedB));

        $newRatingA = max(self::MIN_RATING, $ratingA + $deltaA);
        $newRatingB = max(self::MIN_RATING, $ratingB + $deltaB);

        return [
            'new_rating_a' => $newRatingA,
            'new_rating_b' => $newRatingB,
            'delta_a' => $newRatingA - $ratingA,
            'delta_b' => $newRatingB - $ratingB,
        ];
    }

    public function updateMatchRatings(User $playerA, User $playerB, ?int $winnerId): array
    {
        $scoreA = match (true) {
            $winnerId === null => 0.5,
            $winnerId === $playerA->id => 1.0,
            default => 0.0,
        };

        $result = $this->calculate((int) $playerA->rank, (int) $playerB->rank, $scoreA);

        $playerA->update(['rank' => $result['new_rating_a']]);
        $playerB->update(['rank' => $result['new_rating_b']]);

        return $result;
    }
}