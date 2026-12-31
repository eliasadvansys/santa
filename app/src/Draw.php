<?php

declare(strict_types=1);

namespace Santa;

/**
 * The draw: shuffle the members and chain them into one circle, so every member gives exactly
 * once, receives exactly once and never draws themselves.
 */
final class Draw
{
    public const MIN_MEMBERS = 3;

    /**
     * @param list<int> $memberIds
     * @return array<int, int> giver member id => recipient member id
     */
    public static function assign(array $memberIds): array
    {
        $ids = array_values(array_unique($memberIds));
        if (count($ids) < self::MIN_MEMBERS) {
            throw new \InvalidArgumentException('At least ' . self::MIN_MEMBERS . ' members are needed.');
        }
        // Fisher–Yates with a cryptographic source: nobody can predict the circle
        for ($i = count($ids) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        }
        $pairs = [];
        $n = count($ids);
        foreach ($ids as $i => $giver) {
            $pairs[$giver] = $ids[($i + 1) % $n];
        }

        return $pairs;
    }
}
