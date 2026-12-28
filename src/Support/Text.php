<?php

namespace Bitpixel\TrafficBeacon\Support;

/**
 * Makes text safe to send as JSON and short enough for the dashboard to accept.
 */
final class Text
{
    /**
     * Invalid UTF-8 (such as binary data in an error message) is replaced, and NUL bytes removed.
     */
    public static function clean(string $text, ?int $limit = null): string
    {
        $text = str_replace("\0", '', mb_scrub($text, 'UTF-8'));

        return $limit === null ? $text : mb_substr($text, 0, $limit, 'UTF-8');
    }

    /**
     * A class name. An anonymous class loses the file path PHP puts after its name.
     */
    public static function className(string $class): string
    {
        return self::clean(explode("\0", $class, 2)[0], 255);
    }

    /**
     * Every string in a payload, made safe to encode.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public static function cleanAll(array $payload): array
    {
        array_walk_recursive($payload, function (mixed &$value): void {
            if (is_string($value)) {
                $value = self::clean($value);
            }
        });

        return $payload;
    }
}
