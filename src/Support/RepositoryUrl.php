<?php

namespace Amplify\System\Cms\Support;

class RepositoryUrl
{
    public static function github(string $url): array
    {
        $parts = self::pathParts($url);
        if (count($parts) < 2) {
            throw new \RuntimeException('Invalid GitHub repository URL.');
        }

        return [$parts[0], preg_replace('/\.git$/i', '', $parts[1])];
    }

    public static function gitlabProject(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $path = trim((string) $path, '/');
        if ($path === '') {
            throw new \RuntimeException('Invalid GitLab project URL.');
        }

        return rawurlencode(preg_replace('/\.git$/i', '', $path));
    }

    public static function validate(string $url, bool $allowSsh = false): void
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['host'])) {
            throw new \RuntimeException('Invalid repository URL.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $allowed = $allowSsh ? ['https', 'ssh', 'git'] : ['https'];

        if (!in_array($scheme, $allowed, true)) {
            throw new \RuntimeException('Repository URL scheme is not allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException(
                'Do not embed credentials in repository URLs; use the credentials column.'
            );
        }
    }

    private static function pathParts(string $url): array
    {
        $path = parse_url($url, PHP_URL_PATH);
        return array_values(array_filter(explode('/', trim((string) $path, '/'))));
    }
}
