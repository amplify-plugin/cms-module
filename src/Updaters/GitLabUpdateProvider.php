<?php

namespace Amplify\System\Cms\Updaters;

use Amplify\System\Cms\Contracts\ThemeContract;
use Amplify\System\Cms\Support\RepositoryUrl;

class GitLabUpdateProvider extends AbstractHttpUpdateProvider implements ThemeContract
{
    private ?string $downloadUrl = null;

    public function downloadUrl(): ?string
    {
        return $this->downloadUrl;
    }

    private function baseUrl(array $source): string
    {
        RepositoryUrl::validate($source['url']);
        $parts = parse_url($source['url']);
        $host = ($parts['scheme'] ?? 'https').'://'.$parts['host'];
        return rtrim($source['api_url'] ?? ($host.'/api/v4'), '/');
    }

    private function project(array $source): string
    {
        return RepositoryUrl::gitlabProject($source['url']);
    }

    private function client(array $credentials = [])
    {
        $token = $credentials['token'] ?? $credentials['private_token'] ?? null;
        $http = $this->http();

        return $token ? $http->withHeaders(['PRIVATE-TOKEN' => $token]) : $http;
    }

    public function getVersions(array $source, array $credentials = []): array
    {
        $url = $this->baseUrl($source).'/projects/'.$this->project($source).'/releases';
        $response = $this->client($credentials)->get($url, ['per_page' => 100]);

        if (!$response->successful()) {
            throw new \RuntimeException(
                "GitLab releases request failed ({$response->status()})."
            );
        }

        return array_map(function ($release) {
            return [
                'version' => $release['tag_name'] ?? '',
                'name' => $release['name'] ?? null,
                'description' => $release['description'] ?? null,
                'released_at' => $release['released_at'] ?? null,
                'prerelease' => false,
                'draft' => false,
                'commit' => $release['commit']['id'] ?? null,
                'provider_data' => $release,
            ];
        }, $response->json() ?? []);
    }

    public function getRelease(array $source, string $version, array $credentials = []): array
    {
        $url = $this->baseUrl($source).'/projects/'.$this->project($source)
            .'/releases/'.rawurlencode($version);

        $response = $this->client($credentials)->get($url);

        if (!$response->successful()) {
            throw new \RuntimeException(
                "GitLab release lookup failed ({$response->status()})."
            );
        }

        $release = $response->json();

        return [
            'version' => $release['tag_name'] ?? $version,
            'name' => $release['name'] ?? null,
            'description' => $release['description'] ?? null,
            'released_at' => $release['released_at'] ?? null,
            'prerelease' => false,
            'draft' => false,
            'commit' => $release['commit']['id'] ?? null,
            'download' => [
                'type' => 'zip',
                'url' => $release['_links']['self'] ?? null,
                'assets' => $release['assets'] ?? [],
            ],
            'provider_data' => $release,
        ];
    }

    public function getDownloads(array $source, string $version, array $credentials = []): \Illuminate\Http\Client\PendingRequest
    {
        $release = $this->getRelease($source, $version, $credentials);

        $downloadUrl = $release['download']['url'] ?? null;

        if (!$downloadUrl) {
            throw new \RuntimeException("No zip download available for release {$version}.");
        }

        $this->downloadUrl = $downloadUrl;

        return $this->client($credentials)->accept('application/octet-stream');
    }
}
