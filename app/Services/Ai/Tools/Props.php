<?php

namespace App\Services\Ai\Tools;

/**
 * JSON Schema pieces the tools share, so "from" means the same thing in every
 * tool's published schema.
 */
final class Props
{
    /** @param array<string, array<string, mixed>> $properties */
    public static function object(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => (object) $properties, 'additionalProperties' => false];
        if ($required) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    public static function from(string $default): array
    {
        return ['type' => 'string', 'description' => "First day, YYYY-MM-DD, UTC. Default: {$default}."];
    }

    public static function to(): array
    {
        return ['type' => 'string', 'description' => 'Last day (included), YYYY-MM-DD, UTC. Default: today.'];
    }

    public static function exchange(): array
    {
        return ['type' => 'string', 'enum' => ['binance', 'bybit', 'mexc'], 'description' => 'One exchange only. Default: all three.'];
    }

    public static function coin(): array
    {
        return ['type' => 'string', 'description' => 'Coin, e.g. "LTC" (LTCUSDT and LTC_USDT also work). Default: every coin.'];
    }

    public static function owner(): array
    {
        return ['type' => 'string', 'description' => 'Part of a person\'s name or account name, e.g. "Juan". Default: everyone.'];
    }

    /** The `who` filter's values, read by every tool that takes it. */
    public const WHO = ['all', 'master', 'submaster', 'customers', 'staff'];

    /**
     * Roles that are neither a customer nor a house account: what who=staff
     * means. The sub-master is a house account, not staff.
     */
    public const NOT_STAFF = ['user', 'master', 'submaster'];

    public static function who(string $default): array
    {
        return [
            'type' => 'string',
            'enum' => self::WHO,
            'description' => 'Whose accounts: master = the house account the main strategy runs on; submaster = the second '
                ."house account, trading its own QuantLab signals; customers = paying users; staff = admins, developers, testers. Default: {$default}.",
        ];
    }

    /** The signal-feed filter. */
    public static function feed(string $description): array
    {
        return ['type' => 'string', 'enum' => ['main', 'test', 'submaster', 'all'], 'description' => $description];
    }

    public static function limit(int $default, int $max): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'maximum' => $max, 'description' => "Rows to return (max {$max}). Default: {$default}."];
    }

    public static function offset(): array
    {
        return ['type' => 'integer', 'minimum' => 0, 'description' => 'Rows to skip, for the next page. Default: 0.'];
    }
}
