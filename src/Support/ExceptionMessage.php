<?php

namespace Bitpixel\TrafficBeacon\Support;

use DateTimeInterface;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * An exception's message without the values of a failed database query, which can be
 * anyone's personal data: the SQL keeps its `?` placeholders, and the values are taken
 * out of the database's own error too ("Duplicate entry '?' for key 'users_email_unique'").
 * Other messages stay as they are, unless they repeat a failed query's.
 */
final class ExceptionMessage
{
    /** How deep to look for a failed query behind an exception. */
    private const int MAX_DEPTH = 10;

    /**
     * Where databases quote a row's values in their errors: MySQL and MariaDB, then
     * PostgreSQL, then SQL Server.
     */
    private const array QUOTED_VALUES = [
        "/(Duplicate entry )'.*'( for key )/s" => "$1'?'$2",
        "/(Incorrect [\w ]+ value: |Truncated incorrect [\w ]+ value: )'.*?'(?= for column| at row|$)/s" => "$1'?'",
        '/(Key \([^)]*\)=)\(.*?\)(?= (?:already exists|is not present|is still referenced|conflicts))/s' => '$1(?)',
        '/(Failing row contains )\(.*\)/s' => '$1(?)',
        '/(invalid input (?:syntax|value) for [\w ]+: )".*?"/s' => '$1"?"',
        '/(The duplicate key value is )\(.*?\)/s' => '$1(?)',
    ];

    public static function for(Throwable $exception): string
    {
        $message = $exception->getMessage();
        $cause = $exception;

        for ($depth = 0; $cause !== null && $depth < self::MAX_DEPTH; $depth++, $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                $message = self::withoutQueryValues($message, $cause);
            }
        }

        return Text::clean($message);
    }

    /**
     * The message of an exception that caused another one, which may be the database's own
     * error behind a failed query.
     */
    public static function ofCause(Throwable $cause, Throwable $exception): string
    {
        $message = self::for($cause);

        for ($depth = 0; $exception !== null && $exception !== $cause && $depth < self::MAX_DEPTH; $depth++, $exception = $exception->getPrevious()) {
            if ($exception instanceof QueryException) {
                $message = self::withoutQueryValues($message, $exception);
            }
        }

        return Text::clean($message);
    }

    private static function withoutQueryValues(string $message, QueryException $query): string
    {
        $driver = (string) $query->getPrevious()?->getMessage();
        $safeDriver = self::withoutValues($driver, $query->getBindings());

        // SQL written with its values in it ("where email = 'jane@…'") loses them too.
        $sql = (string) preg_replace("/'(?:[^'\\\\]|''|\\\\.)*'/s", "'?'", $query->getSql());
        $safe = "{$safeDriver} (Connection: {$query->getConnectionName()}, SQL: {$sql})";

        $message = str_replace($query->getMessage(), $safe, $message);

        return $driver === '' ? $message : str_replace($driver, $safeDriver, $message);
    }

    /**
     * @param  array<array-key, mixed>  $bindings
     */
    private static function withoutValues(string $message, array $bindings): string
    {
        $message = (string) preg_replace(array_keys(self::QUOTED_VALUES), array_values(self::QUOTED_VALUES), $message);

        $values = [];

        foreach ($bindings as $binding) {
            $value = $binding instanceof DateTimeInterface ? $binding->format('Y-m-d H:i:s') : (is_scalar($binding) ? (string) $binding : '');

            // Very short values would blank out unrelated parts of the message.
            if (strlen($value) >= 4) {
                $values[] = $value;
            }
        }

        usort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return str_replace($values, '?', $message);
    }
}
