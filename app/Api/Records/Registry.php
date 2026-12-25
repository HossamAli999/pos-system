<?php

namespace App\Api\Records;

use App\Http\Controllers\Api\V1\RecordController;

/** Every module of the app's general screens. */
class Registry
{
    const AREAS = [
        Stock::class,
        Catalog::class,
        Sales::class,
        Purchasing::class,
        Hr::class,
        Operations::class,
        Books::class,
        Front::class,
    ];

    /** @return array<string, Module> */
    public static function all(?RecordController $api = null): array
    {
        $api ??= app(RecordController::class);
        $modules = [];
        foreach (self::AREAS as $area) {
            foreach ((new $area($api))->modules() as $key => $def) {
                $modules[$key] = new Module($key, $def);
            }
        }

        return $modules;
    }

    /** The app's screen for a portal page, by its path; null when the app has none here. */
    public static function routeFor(array $modules, string $path, ?string $query): ?string
    {
        foreach ($modules as $module) {
            if ($module->get('path') === $path && $module->allows('view')) {
                parse_str((string) $query, $args);
                unset($args['type']);

                return '/records/'.$module->key.($args ? '?'.http_build_query($args) : '');
            }
            if ($module->get('create_path') === $path && $module->allows('create')) {
                parse_str((string) $query, $args);

                return '/records/'.$module->key.'/new'.($args ? '?'.http_build_query($args) : '');
            }
        }

        static $reports;
        $reports ??= collect(app(\App\Api\Reports\Reports::class)->all())->whereNotNull('path')->map(fn ($r, $key) => [$r['path'], '/report/'.$key])->pluck(1, 0);

        return $reports[$path] ?? null;
    }
}
