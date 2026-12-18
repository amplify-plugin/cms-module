<?php

namespace Amplify\System\Cms\Services;

use Amplify\System\Cms\Models\Theme;
//use Amplify\System\Cms\Support\RepositoryUrl;
use Amplify\System\Cms\Rules\ThemeFile;
use Amplify\System\Cms\Rules\ThemeVersion;
use Amplify\System\Cms\Updaters\GitHubUpdateProvider;
use Amplify\System\Cms\Updaters\GitLabUpdateProvider;
use Amplify\System\Cms\Updaters\GitUpdateProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Yaml\Yaml;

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
            ->timeout(300)
            ->connectTimeout(30)
            ->get($downloadUrl);

        if ($response->failed()) {
            throw new \RuntimeException(
                "Failed to download theme release: HTTP {$response->status()} from {$downloadUrl}"
            );
        }

        file_put_contents("some.txt", $response->body());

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
    public function sync(): mixed
    {
        $themes = glob(base_path('themes/*/theme.yaml'));

        if (empty($themes)) {
            return 'No valid theme configurations found';
        }

        $errors = [];
        $configurations = [];
        $folders = [];


        //config file validation
        foreach ($themes as $theme) {
            $folder = basename(dirname($theme));
            $folders[] = $folder;
            $temp = Yaml::parseFile($theme);

            $validator = $this->verifyConfig($temp, $folder);

            if ($validator->fails()) {
                $messages = implode("</li><li>", Arr::flatten($validator->errors()->toArray()));
                $errors[] = "Theme <strong>" . ucfirst($folder) . "</strong> has some errors.<br>"
                    . "<ul class='list-unstyled'><li>{$messages}</li></ul>";

                continue;
            }

            $optionNames = array_column($temp['options'] ?? [], 'name');

            if (count($optionNames) !== count(array_unique($optionNames))) {
                $errors[] = "Theme <strong>" . ucfirst($folder) . "</strong> has duplicate option names.<br>";

                continue;
            }

            $configurations[$folder] = $temp;
        }

        if (!empty($errors)) {
            return ['error' => $errors];
        }

        $report = [];

        //update and create theme
        foreach ($configurations as $slug => $config) {
            try {
                DB::transaction(function () use ($slug, $config, &$report) {
                    $template = Theme::withTrashed()->where('slug', $slug)->first();

                    if ($template === null) {
                        $config['is_new'] = true;
                        $this->createTheme($config);
                        $report['success'][] = "Theme {$config['name']} installed successfully.";
                    } else {

                        if ($template->trashed()) {
                            $template->restore();
                        }

                        $config['options'] = $this->mergeThemeOptions($template->options ?? [], $config['options'] ?? []);
                        $config['is_new'] = false;
                        $config['is_updated'] = true;
                        $template->update($config);
                        $report['warning'][] = "Theme {$config['name']} updated successfully.";
                    }
                });
            } catch (\Throwable $e) {
                $report['error'][] = "Theme <strong>" . ucfirst($slug) . "</strong> synchronization failed: {$e->getMessage()}";
            }
        }

        // delete not available themes
        Theme::whereNotIn('slug', $folders)
            ->get()->each(function ($template) use (&$report) {
                DB::transaction(function () use ($template, &$report) {
                    $template->delete();

                    $report['error'][] = "{$template->name} theme successfully deleted.";
                });
            });

        return $report;
    }

    private function mergeThemeOptions(array $databaseOptions, array $configurationOptions): array
    {
        $existing = collect($databaseOptions)->keyBy('name');
        $merged = [];

        foreach ($configurationOptions as $option) {
            $current = $existing->get($option['name']);

            if ($current !== null && array_key_exists('value', $current)) {
                $option['value'] = $current['value'];
            }

            $merged[] = $option;
        }

        return $merged;
    }

    public function verifyConfig(array $data = [], string $folder = 'tmp', bool $new = false): \Illuminate\Validation\Validator
    {
        if ($theme = Theme::withTrashed()->where('slug', $data['slug'])->first()) {
            $theme->restore();
        }

        $slugRules = ['required', 'string', 'min:3', 'max:255', 'ascii'];

        if ($new) {
            $slugRules[] = 'unique:templates,slug';
        }

        return Validator::make($data, [
            'name' => 'required|string|min:3|max:255|ascii',
            'slug' => $slugRules,
            'author' => 'required|array|min:1',
            'author.*' => ['required', 'string', 'regex:/^[^<>]+<[^<>\s@]+@[^<>\s@]+\.[^<>\s@]+>$/'],
            'version' => ['required', 'string', new ThemeVersion],
            'description' => 'present|string|ascii',
            'asset' => ['nullable', new ThemeFile($folder, 'mix-manifest.json')],
            'layout' => ['nullable', new ThemeFile($folder, 'index.blade.php')],
            'readme' => ['nullable', new ThemeFile($folder)],
            'changelog' => ['nullable', new ThemeFile($folder)],
            'screenshot' => ['nullable', new ThemeFile($folder)],
            'options' => 'present|array',
            'options.*.name' => 'required|string|ascii',
            'options.*.label' => 'required|string|ascii',
            'options.*.type' => 'required|string|ascii',
            'options.*.value' => 'present|nullable|ascii',
            'options.*.tab' => 'present|nullable|ascii',
        ], [
            'author.regex' => 'The author is invalid. Format: Name <example@example.com>',
        ]);
    }

    public function createTheme(array $config)
    {
        return Theme::create([
            'name' => $config['name'],
            'slug' => $config['slug'],
            'author' => $config['author'] ?? null,
            'version' => $config['version'] ?? null,
            'description' => $config['description'] ?? null,
            'readme' => $config['readme'] ?? null,
            'screenshot' => $config['screenshot'] != null
                ? str_contains($config['screenshot'], 'http')
                    ? $config['screenshot']
                    : "themes/{$config['slug']}/" . ($config['asset'] ? $config['asset'] . '/' : '') . $config['screenshot']
                : null,
            'options' => $config['options'] ?? [],
            'layout' => $config['layout'] ?? '',
            'asset' => $config['asset'] ?? null,
            'changelog' => $config['changelog'] ?? null,
            'is_new' => true
        ]);
    }
}
