<?php
declare(strict_types=1);

namespace Crustum\Ai\Utility;

/**
 * Minimal time-sortable UUID v7 generator.
 *
 * CakePHP 5.4 `Text::uuid()` generates v4; ids here must sort chronologically (uuid v7 layout).
 *
 * Values generated within the same process are strictly increasing: when several
 * ids land in the same millisecond the random part is incremented by random
 * 24-bit amounts drawn from a hashed seed pool instead of being re-randomized,
 * so lexicographic order matches creation order in-process without giving up
 * unpredictability of the next value. The increment strategy follows the
 * Symfony Uid / Ramsey `UnixTimeGenerator` approach.
 */
final class Uuid
{
    /**
     * Unix epoch milliseconds of the last generated value.
     *
     * @var int
     */
    private static int $lastTimestamp = -1;

    /**
     * Random part of the last generated value as five 16-bit words,
     * with the version and variant bits masked out.
     *
     * @var array<int, int>
     */
    private static array $rand = [];

    /**
     * Entropy seed the random increments are derived from.
     *
     * @var string|null
     */
    private static ?string $seed = null;

    /**
     * Remaining derived increments, consumed from the highest index down.
     *
     * @var array<int, int>
     */
    private static array $seedParts = [];

    /**
     * Index of the next seed part to consume.
     *
     * @var int
     */
    private static int $seedIndex = 0;

    /**
     * Generate a time-sortable UUID v7 string.
     *
     * @return string
     */
    public static function v7(): string
    {
        $timestamp = intval(microtime(true) * 1000);

        if ($timestamp > self::$lastTimestamp) {
            self::$lastTimestamp = $timestamp;
            self::randomize();
        } else {
            self::increment();
            $timestamp = self::$lastTimestamp;
        }

        $bytes = pack('J', $timestamp);
        $bytes = substr($bytes, -6)
            . pack(
                'n*',
                self::$rand[1] | 0x7000,
                self::$rand[2] | 0x8000,
                self::$rand[3],
                self::$rand[4],
                self::$rand[5],
            );

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Draw a fresh random part for a new millisecond.
     *
     * @return void
     */
    private static function randomize(): void
    {
        self::$seed = self::$seed === null ? random_bytes(16) : random_bytes(10);

        $rand = unpack('n*', self::$seed);
        self::$rand = array_slice($rand, 0, 5, true);
        self::$rand[1] &= 0x0FFF;
        self::$rand[2] &= 0x3FFF;
    }

    /**
     * Increment the random part by the next derived random amount,
     * carrying into the timestamp on overflow.
     *
     * @return void
     */
    private static function increment(): void
    {
        if (self::$seedIndex === 0 && self::$seed !== null) {
            self::$seed = hash('sha512', self::$seed, true);

            $parts = unpack('l*', self::$seed);
            $parts[] = ($parts[1] >> 8 & 0xFF0000) | ($parts[2] >> 16 & 0xFF00) | ($parts[3] >> 24 & 0xFF);
            $parts[] = ($parts[4] >> 8 & 0xFF0000) | ($parts[5] >> 16 & 0xFF00) | ($parts[6] >> 24 & 0xFF);
            $parts[] = ($parts[7] >> 8 & 0xFF0000) | ($parts[8] >> 16 & 0xFF00) | ($parts[9] >> 24 & 0xFF);
            $parts[] = ($parts[10] >> 8 & 0xFF0000) | ($parts[11] >> 16 & 0xFF00) | ($parts[12] >> 24 & 0xFF);
            $parts[] = ($parts[13] >> 8 & 0xFF0000) | ($parts[14] >> 16 & 0xFF00) | ($parts[15] >> 24 & 0xFF);

            self::$seedParts = $parts;
            self::$seedIndex = 21;
        }

        $increment = self::$seedParts[self::$seedIndex--] & 0xFFFFFF;

        $sum = self::$rand[5] + $increment;
        self::$rand[5] = $sum & 0xFFFF;
        $carry = $sum >> 16;

        for ($i = 4; $i >= 3; $i--) {
            $sum = self::$rand[$i] + $carry;
            self::$rand[$i] = $sum & 0xFFFF;
            $carry = $sum >> 16;
            if ($carry === 0) {
                return;
            }
        }

        $sum = self::$rand[2] + $carry;
        self::$rand[2] = $sum & 0x3FFF;
        $carry = $sum >> 14;

        if ($carry === 0) {
            return;
        }

        $sum = self::$rand[1] + $carry;
        self::$rand[1] = $sum & 0x0FFF;

        if (($sum >> 12) === 0) {
            return;
        }

        self::$lastTimestamp++;
        self::randomize();
    }
}
