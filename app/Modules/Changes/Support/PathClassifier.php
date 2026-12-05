<?php

declare(strict_types=1);

namespace App\Modules\Changes\Support;

/**
 * Turns a file path into what a reviewer thinks in: the module it belongs
 * to, whether it is a test, and whether it is noise (lockfiles, builds,
 * generated code) that would make every PR look like a collision.
 */
final class PathClassifier
{
    private const NOISE_FILES = [
        'composer.lock', 'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml', 'bun.lockb',
        'Gemfile.lock', 'poetry.lock', 'Cargo.lock', 'go.sum',
    ];

    private const NOISE_PREFIXES = [
        'public/build/', 'dist/', 'build/', 'vendor/', 'node_modules/',
        'resources/js/actions/', 'resources/js/routes/', 'resources/js/wayfinder/',
    ];

    public static function module(string $path): string
    {
        $parts = array_values(array_filter(explode('/', $path), fn ($p) => $p !== ''));

        // Modular layouts: app/Modules/Issues/…, src/Billing/…, packages/foo/…
        foreach (['app/Modules', 'src/Modules', 'modules', 'packages', 'apps'] as $root) {
            $rootParts = explode('/', $root);
            $n = count($rootParts);
            if (count($parts) > $n && array_slice($parts, 0, $n) === $rootParts) {
                return $parts[$n];
            }
        }
        // tests/Feature/Agents/… counts towards the Agents module, so a module
        // card shows how much of its change came with tests.
        if (count($parts) >= 4 && $parts[0] === 'tests') {
            return $parts[2];
        }
        if (count($parts) <= 1) {
            return '(raíz)';
        }

        return count($parts) === 2 ? $parts[0] : $parts[0].'/'.$parts[1];
    }

    public static function isTest(string $path): bool
    {
        $lower = strtolower($path);

        return str_starts_with($lower, 'tests/') || str_starts_with($lower, 'test/')
            || str_contains($lower, '/tests/') || str_contains($lower, '/__tests__/')
            || (bool) preg_match('/(test|spec)\.(php|[jt]sx?|vue|py|rb|go)$/', $lower)
            || (bool) preg_match('/\.(test|spec)\.[a-z]+$/', $lower);
    }

    public static function isNoise(string $path): bool
    {
        if (in_array(basename($path), self::NOISE_FILES, true)) {
            return true;
        }
        foreach (self::NOISE_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return (bool) preg_match('/\.min\.(js|css)$|\.map$/', $path);
    }
}
