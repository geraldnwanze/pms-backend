<?php

namespace App\Support;

/**
 * The plan catalogue (config/plans.php): unit caps, prices and which modules each plan includes.
 */
final class Plans
{
    /** @return array<string,array{name:string,units:?int,price:?int,modules:array<int,string>|string}> */
    public static function all(): array
    {
        return config('plans.plans');
    }

    public static function exists(?string $key): bool
    {
        return $key !== null && isset(self::all()[$key]);
    }

    public static function name(?string $key): ?string
    {
        return self::exists($key) ? self::all()[$key]['name'] : null;
    }

    /** The most units the plan allows; null for no cap (and for no plan at all: nothing is capped then, state decides). */
    public static function unitLimit(?string $key): ?int
    {
        return self::exists($key) ? self::all()[$key]['units'] : null;
    }

    /** @return array<int,string> the modules the plan includes */
    public static function modules(?string $key): array
    {
        if (! self::exists($key)) {
            return [];
        }

        $modules = self::all()[$key]['modules'];

        return $modules === '*' ? Modules::keys() : array_values(array_intersect(Modules::keys(), $modules));
    }

    public static function includes(?string $key, string $module): bool
    {
        return in_array($module, self::modules($key), true);
    }

    /** The cheapest plan that includes the module, by unit cap then price, for "available on …" hints. */
    public static function cheapestWith(string $module): ?string
    {
        $found = null;

        foreach (self::all() as $key => $plan) {
            if (self::includes($key, $module) && ($found === null || ($plan['price'] ?? PHP_INT_MAX) < (self::all()[$found]['price'] ?? PHP_INT_MAX))) {
                $found = $key;
            }
        }

        return $found;
    }

    /** What a pricing page needs. @return array<int,array<string,mixed>> */
    public static function catalogue(): array
    {
        $rows = [];

        foreach (self::all() as $key => $plan) {
            $rows[] = [
                'key' => $key,
                'name' => $plan['name'],
                'units' => $plan['units'],
                'price' => $plan['price'],
                'currency' => config('plans.currency'),
                'modules' => self::modules($key),
                'selectable' => $plan['price'] !== null,
            ];
        }

        return $rows;
    }
}
