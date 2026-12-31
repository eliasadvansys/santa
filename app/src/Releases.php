<?php

declare(strict_types=1);

namespace Santa;

/**
 * Versions of the app, newest first. The notes are in lang/*.php as "release.<version>"
 * (one change per line). "notify" shows the release once to every member who joined
 * before it, as a popup on their next visit; closing it is stored in users.seen_release.
 */
final class Releases
{
    public const ALL = [
        ['version' => '0.3.1', 'date' => '2026-12-02', 'notify' => false],
        ['version' => '0.3.0', 'date' => '2026-12-01', 'notify' => true],
        ['version' => '0.2.1', 'date' => '2026-12-01', 'notify' => false],
        ['version' => '0.2.0', 'date' => '2026-11-30', 'notify' => true],
        ['version' => '0.1.0', 'date' => '2026-11-29', 'notify' => false],
    ];

    public static function current(): string
    {
        return self::ALL[0]['version'];
    }

    /**
     * Releases with a notice that this user has not closed yet, newest first.
     *
     * @return list<array{version: string, date: string, notify: bool}>
     */
    public static function unseen(?string $seen): array
    {
        return array_values(array_filter(
            self::ALL,
            fn (array $r) => $r['notify'] && ($seen === null || $seen === '' || version_compare($r['version'], $seen, '>'))
        ));
    }
}
