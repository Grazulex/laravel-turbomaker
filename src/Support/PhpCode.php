<?php

declare(strict_types=1);

namespace Grazulex\LaravelTurbomaker\Support;

use InvalidArgumentException;

/**
 * Helpers to write values coming from schemas (YAML files, imported tables)
 * into generated PHP files as literals instead of raw code
 */
final class PhpCode
{
    /**
     * A PHP identifier: class, method, property or variable name without namespace
     */
    private const IDENTIFIER = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/';

    /**
     * A class name, optionally namespaced and fully qualified
     */
    private const CLASS_NAME = '/^\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)*$/';

    /**
     * Single-quoted PHP string literal of a value
     */
    public static function string(string $value): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "\\'"], $value)."'";
    }

    /**
     * PHP literal of a scalar value (string, int, float, bool or null)
     *
     * @throws InvalidArgumentException When the value is not a scalar
     */
    public static function scalar(mixed $value): string
    {
        return match (true) {
            is_string($value) => self::string($value),
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? var_export($value, true) : throw new InvalidArgumentException('Default values must be finite numbers'),
            $value === null => 'null',
            default => throw new InvalidArgumentException('Default values must be strings, numbers or booleans, '.get_debug_type($value).' given'),
        };
    }

    /**
     * Whether a value can be written as a PHP identifier
     */
    public static function isIdentifier(string $value): bool
    {
        return preg_match(self::IDENTIFIER, $value) === 1;
    }

    /**
     * Return the value when it is a PHP identifier
     *
     * @throws InvalidArgumentException
     */
    public static function identifier(string $value, string $what = 'name'): string
    {
        if (! self::isIdentifier($value)) {
            throw new InvalidArgumentException("Invalid {$what} '{$value}': only letters, digits and underscores are allowed, and it cannot start with a digit");
        }

        return $value;
    }

    /**
     * Return the value when it is a (namespaced) class name
     *
     * @throws InvalidArgumentException
     */
    public static function className(string $value, string $what = 'class name'): string
    {
        if (preg_match(self::CLASS_NAME, $value) !== 1) {
            throw new InvalidArgumentException("Invalid {$what} '{$value}'");
        }

        return $value;
    }

    /**
     * Property access on $this for an attribute name: $this->title or $this->{'odd name'}
     */
    public static function thisProperty(string $name): string
    {
        return self::isIdentifier($name) ? '$this->'.$name : '$this->{'.self::string($name).'}';
    }
}
