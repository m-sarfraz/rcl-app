<?php

namespace App\Manage;

use App\Manage\Modules;

/** Every module the app can manage. Adding one here adds its routes. */
final class Registry
{
    public const MODULES = [
        Modules\Matches::class,
        Modules\Editions::class,
        Modules\Teams::class,
        Modules\Players::class,
        Modules\Fines::class,
        Modules\Demerits::class,
        Modules\Bans::class,
        Modules\Suspensions::class,
        Modules\Finance::class,
        Modules\Cabinet::class,
        Modules\Sponsors::class,
        Modules\Polls::class,
        Modules\Notices::class,
        Modules\Banners::class,
        Modules\Meetings::class,
    ];

    /** @return array<string, Module> keyed by URL segment */
    public static function all(): array
    {
        static $modules;

        return $modules ??= collect(self::MODULES)
            ->map(fn ($class) => app($class))
            ->keyBy(fn (Module $m) => $m->key())
            ->all();
    }

    public static function get(string $key): Module
    {
        return self::all()[$key] ?? abort(404);
    }
}
