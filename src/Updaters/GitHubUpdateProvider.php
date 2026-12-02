<?php

namespace Amplify\System\Cms\Updaters;

use Amplify\System\Cms\Contracts\ThemeContract;
use Amplify\System\Cms\Support\RepositoryUrl;

class GitHubUpdateProvider extends AbstractHttpUpdateProvider implements ThemeContract
{
    private ?string $downloadUrl = null;

    public function downloadUrl(): ?string
    {
        return $this->downloadUrl;
    }

    private function repository(array $source): array
    {
        RepositoryUrl::validate($source['url']);
        return RepositoryUrl::github($source['url']);
    }

    private function client(array $credentials = [])
    {
        $token = $credentials['token'] ?? $credentials['access_token'] ?? null;
        $http = $this->http()->replaceHeaders(['Accept' => 'application/vnd.github+json']);

        return $token ? $http->withToken($token) : $http;
    }

    public function getVersions(array $source, array $credentials = []): array
    {
        [$owner, $repo] = $this->repository($source);
        $response = $this->client($credentials)->get(
            "https://api.github.com/repos/{$owner}/{$repo}/releases",
            ['per_page' => 100]
        );

        if (!$response->successful()) {
            logger($response->body());
            throw new \RuntimeException(
                "GitHub releases request failed ({$response->status()})."
            );
        }

        return array_map(function ($release) {
            return [
                'version' => $release['tag_name'] ?? '',
                'name' => $release['name'] ?? null,
                'description' => $release['body'] ?? null,
                'released_at' => $release['published_at'] ?? null,
                'prerelease' => (bool) ($release['prerelease'] ?? false),
                'draft' => (bool) ($release['draft'] ?? false),
                'commit' => null,
                'provider_data' => $release,
            ];
        }, $response->json() ?? []);
    }

    public function getRelease(array $source, string $version, array $credentials = []): array
    {
        [$owner, $repo] = $this->repository($source);
        $response = $this->client($credentials)->get(
            "https://api.github.com/repos/{$owner}/{$repo}/releases/tags/".rawurlencode($version)
        );

        if (!$response->successful()) {
            throw new \RuntimeException(
                "GitHub release lookup failed ({$response->status()})."
            );
        }

        $release = $response->json();

        return [
            'version' => $release['tag_name'] ?? $version,
            'name' => $release['name'] ?? null,
            'description' => $release['body'] ?? null,
            'released_at' => $release['published_at'] ?? null,
            'prerelease' => (bool) ($release['prerelease'] ?? false),
            'draft' => (bool) ($release['draft'] ?? false),
            'commit' => null,
            'download' => [
                'type' => 'zip',
                'url' => $release['zipball_url'] ?? null,
                'assets' => $release['assets'] ?? [],
            ],
            'provider_data' => $release,
        ];
    }

    public function getDownloads(array $source, string $version, array $credentials = []): \Illuminate\Http\Client\PendingRequest
    {
        $release = $this->getRelease($source, $version, $credentials);

        $downloadUrl = $release['download']['url'] ?? null;
        $downloadExt = $release['download']['type'] ?? null;

        logger($downloadUrl, [$downloadExt]);

        if (!$downloadUrl) {
            throw new \RuntimeException("No zip download available for release {$version}.");
        }

        $this->downloadUrl = "{$downloadUrl}.{$downloadExt}";

        return $this->client($credentials)
//            ->replaceHeaders(['Accept' => 'application/octet-stream'])
            ;
    }
}
