<?php

declare(strict_types=1);

/*
 * Colours of this installation. Pick a preset (terracota, tinta, bosque,
 * grafito) and, if you want your own, point AIMS_THEME_FILE to a JSON file
 * outside the repository that overrides any colour — see
 * docs/theme.example.json. Read with config(), never env(), so it survives
 * config:cache.
 */
return [
    'preset' => env('AIMS_THEME', 'terracota'),
    'file' => env('AIMS_THEME_FILE'),
];
