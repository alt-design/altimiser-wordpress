<?php

namespace AltDesign\Altimiser;

use InvalidArgumentException;

class Payload
{
    /**
     * Altimiser leaves out a key with no value, and a null or blank value is read the
     * same way.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidArgumentException with a message fit to show somebody
     */
    public static function text(array $payload, string $key, int $limit, bool $required = false): ?string
    {
        $value = $payload[$key] ?? null;

        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $required ? throw new InvalidArgumentException("The {$key} is required.") : null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException("The {$key} has to be text.");
        }

        if (mb_strlen($value) > $limit) {
            throw new InvalidArgumentException("The {$key} can be at most {$limit} characters.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws InvalidArgumentException with a message fit to show somebody
     */
    public static function requiredText(array $payload, string $key, int $limit): string
    {
        return (string) self::text($payload, $key, $limit, required: true);
    }
}
