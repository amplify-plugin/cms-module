<?php

namespace Amplify\System\Cms\Updaters;

use Amplify\System\Cms\Contracts\ThemeContract;
use Amplify\System\Cms\Support\RepositoryUrl;
use Symfony\Component\Process\Process;

class GitUpdateProvider implements ThemeContract
{
    private ?string $downloadUrl = null;

    public function downloadUrl(): ?string
    {
        return $this->downloadUrl;
    }

    private function client(array $credentials = []): \Illuminate\Http\Client\PendingRequest
    {
        $username = $credentials['username'] ?? null;
        $password = $credentials['token'] ?? $credentials['password'] ?? null;

        return $username || $password
            ? \Illuminate\Support\Facades\Http::withBasicAuth((string) $username, (string) $password)
            : \Illuminate\Support\Facades\Http::create();
    }

    public function getVersions(array $source, array $credentials = []): array
    {
        $url = $source['url'];
        RepositoryUrl::validate(
            $url,
            (bool) config('amplify.cms.theme_updates.allow_ssh_git', false)
        );

        $process = new Process(['git', 'ls-remote', '--tags', '--refs', $url]);
        $process->setTimeout((int) config('amplify.cms.theme_updates.git_timeout', 30));
        $this->configureAskPass($process, $credentials);
        $process->run();

        if (!$process->isSuccessful()) {
            throw new \RuntimeException('Git tag discovery failed: '.$this->safeError($process->getErrorOutput()));
        }

        $versions = [];
        foreach (preg_split('/\r?\n/', trim($process->getOutput())) as $line) {
            if (!preg_match('/^([a-f0-9]+)\s+refs\/tags\/(.+)$/i', $line, $matches)) {
                continue;
            }

            $versions[] = [
                'version' => $matches[2],
                'name' => $matches[2],
                'description' => null,
                'released_at' => null,
                'prerelease' => false,
                'draft' => false,
                'commit' => $matches[1],
                'provider_data' => ['tag' => $matches[2], 'commit' => $matches[1]],
            ];
        }

        return $versions;
    }

    public function getRelease(array $source, string $version, array $credentials = []): array
    {
        $release = collect($this->getVersions($source, $credentials))
            ->first(fn ($item) => ltrim($item['version'], 'vV') === ltrim($version, 'vV'));

        if (!$release) {
            throw new \RuntimeException("Git tag {$version} was not found.");
        }

        return [
            ...$release,
            'download' => [
                'type' => 'zip',
                'url' => rtrim($source['url'], '/').'/archive/refs/tags/'.rawurlencode($version).'.zip',
                'assets' => [],
            ],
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

    private function configureAskPass(Process $process, array $credentials): void
    {
        $username = $credentials['username'] ?? null;
        $password = $credentials['token'] ?? $credentials['password'] ?? null;

        if (!$username && !$password) {
            return;
        }

        // GIT_ASKPASS is expected to point to a host-managed helper executable.
        // Never write credentials into the remote URL or process arguments.
        $helper = config('amplify.cms.theme_updates.git_askpass');
        if (!$helper || !is_executable($helper)) {
            throw new \RuntimeException(
                'Private generic Git authentication requires a configured executable GIT_ASKPASS helper.'
            );
        }

        $process->setEnv([
            'GIT_ASKPASS' => $helper,
            'GIT_TERMINAL_PROMPT' => '0',
            'AMPLIFY_GIT_USERNAME' => (string) $username,
            'AMPLIFY_GIT_PASSWORD' => (string) $password,
        ]);
    }

    private function safeError(string $error): string
    {
        return mb_substr(preg_replace('/https?:\/\/[^@\s]+@/', 'https://[redacted]@', $error), 0, 1000);
    }
}
