<?php

namespace Amplify\System\Cms\Services;

use Amplify\System\Cms\Models\Theme;
//use Amplify\System\Cms\Support\RepositoryUrl;
use Amplify\System\Cms\Updaters\GitHubUpdateProvider;
use Amplify\System\Cms\Updaters\GitLabUpdateProvider;
use Amplify\System\Cms\Updaters\GitUpdateProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

class ThemeUpdateManager
{
    public function __construct(
        private ThemeVersionResolver $resolver,
        private GitHubUpdateProvider $github,
        private GitLabUpdateProvider $gitlab,
        private GitUpdateProvider $git
    ) {}

    public function check(Theme $theme): array
    {
        $config = $theme->config();

        $updates = Arr::get($config, 'updates', []);

        if (!($updates['enabled'] ?? false)) {
            return [
                'request' => ['enabled' => false],
                'response' => ['status' => 'disabled'],
                'update_info' => [
                    'status' => 'disabled',
                    'checked_at' => now()->toIso8601String(),
                ],
            ];
        }

        $source = $updates['source'] ?? [];
        $type = strtolower($source['type'] ?? '');
        $url = $source['url'] ?? '';

        if (!$url) {
            throw new \RuntimeException('Theme update source URL is missing.');
        }

        $provider = match ($type) {
            'github' => $this->github,
            'gitlab' => $this->gitlab,
            'git' => $this->git,
            default => throw new \RuntimeException("Unsupported update provider: {$type}"),
        };

        $credentials = $this->credentialsFor($theme, $type);

        $versions = $provider->getVersions($source, $credentials);

        $constraint = $source['reference'] ?? '*';
        $channel = $updates['channel'] ?? 'stable';
        $latest = $this->resolver->resolve($versions, $constraint, $channel);

        $currentVersion = (string) ($theme->version ?? '0.0.0');
        $latestVersion = $latest['version'] ?? null;

        $available = $latestVersion
            && version_compare(ltrim($latestVersion, 'vV'), ltrim($currentVersion, 'vV'), '>');

        $release = $latest
            ? $provider->getRelease($source, $latestVersion, $credentials)
            : null;

        $response = [
            'provider' => $type,
            'versions_found' => count($versions),
            // Preserve the complete provider release/tag response in the check log.
            'versions' => $versions,
            'selected_release' => $release,
        ];

        return [
            'request' => [
                'provider' => $type,
                'repository' => $url,
                'channel' => $channel,
                'constraint' => $constraint,
                'prefer' => $source['prefer'] ?? 'dist',
            ],
            'response' => $response,
            'update_info' => [
                'status' => $available ? 'available' : 'latest',
                'provider' => $type,
                'channel' => $channel,
                'current_version' => $currentVersion,
                'latest_version' => $latestVersion,
                'checked_at' => now()->toIso8601String(),
                'release' => $release,
            ],
        ];
    }

    private function credentialsFor(object $theme, string $provider): array
    {
        $credential = $theme->credential ?? [];

        return Arr::get($credential, $provider, []);
    }

    /**
     * @throws ConnectionException
     */
    public function update(Theme $theme): array
    {
        $config = $theme->config();

        $updates = Arr::get($config, 'updates', []);

        if (!($updates['enabled'] ?? false)) {
            return [
                'request' => ['enabled' => false],
                'response' => ['status' => 'disabled'],
                'update_info' => [
                    'status' => 'disabled',
                    'checked_at' => now()->toIso8601String(),
                ],
            ];
        }

        $source = $updates['source'] ?? [];
        $type = strtolower($source['type'] ?? '');
        $url = $source['url'] ?? '';

        if (!$url) {
            throw new \RuntimeException('Theme update source URL is missing.');
        }

        $provider = match ($type) {
            'github' => $this->github,
            'gitlab' => $this->gitlab,
            'git' => $this->git,
            default => throw new \RuntimeException("Unsupported update provider: {$type}"),
        };

        $credentials = $this->credentialsFor($theme, $type);

        $latestVersion = $theme->update_info['latest_version'] ?? null;

        if (!$latestVersion) {
            throw new \RuntimeException('No latest version resolved. Run a check before updating.');
        }

        $downloader = $provider->getDownloads($source, $latestVersion, $credentials);

        $downloadUrl = $provider->downloadUrl();

        if (!$downloadUrl) {
            throw new \RuntimeException('Theme release download URL is missing.');
        }

        $themesPath = base_path('themes');

        $zipPath = $themesPath . DIRECTORY_SEPARATOR .'latest-release.zip';

        $response = $downloader
            ->withOptions([
                'sink' => $zipPath,
                'stream' => true,
            ])
            ->get($downloadUrl);

        if ($response->failed()) {
            throw new \RuntimeException(
                "Failed to download theme release: HTTP {$response->status()} from {$downloadUrl}"
            );
        }

        $response->body();

        if (!is_file($zipPath) || filesize($zipPath) === 0) {
            throw new \RuntimeException("Theme archive was not written to {$zipPath}.");
        }

//        $this->extractZip($zipPath, $themesPath);

        return [
            'request' => [
                'provider' => $type,
                'repository' => $url,
                'download_url' => $downloadUrl,
                'destination' => $zipPath,
            ],
            'response' => [
                'status' => 'extracted',
                'zip_path' => $zipPath,
                'extract_path' => $themesPath,
                'http_status' => $response->status(),
            ],
            'update_info' => [
                'status' => 'updated',
                'provider' => $type,
                'version' => $latestVersion,
                'updated_at' => now()->toIso8601String(),
            ],
        ];
    }

    private function extractZip(string $zipPath, string $destination): void
    {
        $zip = new \ZipArchive;

        $result = $zip->open($zipPath);

        if ($result !== true) {
            throw new \RuntimeException("Unable to open theme archive (code {$result}): {$zipPath}");
        }

        $zip->extractTo($destination);
        $zip->close();
    }
}
