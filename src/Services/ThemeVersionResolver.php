<?php

namespace Amplify\System\Cms\Services;

use Amplify\System\Cms\Support\SemanticVersion;

class ThemeVersionResolver
{
    public function resolve(array $versions, string $constraint, string $channel = 'stable'): ?array
    {
        $allowed = [];

        foreach ($versions as $release) {
            $tag = (string) ($release['version'] ?? '');
            $normalized = SemanticVersion::normalize($tag);

            if (!$normalized || !SemanticVersion::satisfies($normalized, $constraint)) {
                continue;
            }

            $isPrerelease = (bool) ($release['prerelease'] ?? false)
                || SemanticVersion::isPrerelease($normalized);

            if ($channel === 'stable' && ($isPrerelease || ($release['draft'] ?? false))) {
                continue;
            }

            if ($channel === 'beta' && !in_array($channel, ['beta'], true)) {
                // Stable releases remain eligible on beta channel.
            }

            if (!in_array($channel, ['stable', 'beta', 'alpha', 'dev'], true)) {
                throw new \RuntimeException("Unsupported update channel: {$channel}");
            }

            $release['_normalized_version'] = $normalized;
            $allowed[] = $release;
        }

        usort($allowed, fn ($a, $b) => version_compare(
            $a['_normalized_version'],
            $b['_normalized_version']
        ));

        if (!$allowed) {
            return null;
        }

        $latest = end($allowed);
        unset($latest['_normalized_version']);

        return $latest;
    }
}
