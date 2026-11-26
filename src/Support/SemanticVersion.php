<?php

namespace Amplify\System\Cms\Support;

/**
 * Small SemVer constraint matcher for common theme constraints:
 * exact versions, *, ^, ~, >=, >, <=, <, and || alternatives.
 * For complex Composer-style constraints, replace this class with a vetted
 * SemVer library; no Composer package resolver is used by this feature.
 */
class SemanticVersion
{
    public static function normalize(string $version): ?string
    {
        $version = trim($version);
        $version = preg_replace('/^[vV]/', '', $version);

        if (!preg_match(
            '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z.-]+))?(?:\+[0-9A-Za-z.-]+)?$/',
            $version,
            $m
        )) {
            return null;
        }

        return $m[1].'.'.$m[2].'.'.$m[3].(isset($m[4]) && $m[4] !== '' ? '-'.$m[4] : '');
    }

    public static function isPrerelease(string $version): bool
    {
        return str_contains((string) self::normalize($version), '-');
    }

    public static function satisfies(string $version, string $constraint): bool
    {
        $normalized = self::normalize($version);
        if (!$normalized) {
            return false;
        }

        foreach (preg_split('/\s*\|\|\s*/', trim($constraint)) as $alternative) {
            if (self::matchesAndConstraint($normalized, trim($alternative))) {
                return true;
            }
        }

        return false;
    }

    private static function matchesAndConstraint(string $version, string $constraint): bool
    {
        if ($constraint === '' || $constraint === '*') {
            return true;
        }

        $tokens = preg_split('/\s*,\s*|\s+/', trim($constraint));
        foreach ($tokens as $token) {
            if ($token === '' || $token === '||') {
                continue;
            }

            if (!self::matchesToken($version, $token)) {
                return false;
            }
        }

        return true;
    }

    private static function matchesToken(string $version, string $token): bool
    {
        if (preg_match('/^(\^|~)(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $token, $m)) {
            $base = ($m[2] ?? '0').'.'.($m[3] ?? '0').'.'.($m[4] ?? '0');
            $upper = self::upperBound($base, $m[1] === '^');
            return version_compare($version, $base, '>=')
                && version_compare($version, $upper, '<');
        }

        if (preg_match('/^(>=|<=|>|<|=)?(v?\d+)(?:\.(\d+))?(?:\.(\d+))?(?:-([0-9A-Za-z.-]+))?$/', $token, $m)) {
            $target = ltrim($m[2], 'vV').'.'.($m[3] ?? '0').'.'.($m[4] ?? '0');
            if (!empty($m[5])) {
                $target .= '-'.$m[5];
            }
            return version_compare($version, $target, $m[1] ?: '==');
        }

        return false;
    }

    private static function upperBound(string $version, bool $caret): string
    {
        [$major, $minor, $patch] = array_map('intval', explode('.', $version));

        if (!$caret) {
            return "{$major}.".($minor + 1).".0";
        }

        if ($major > 0) {
            return ($major + 1).".0.0";
        }

        if ($minor > 0) {
            return "0.".($minor + 1).".0";
        }

        return "0.0.".($patch + 1);
    }
}
