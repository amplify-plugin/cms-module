<?php

namespace Amplify\System\Cms\Http\Controllers;

use Amplify\System\Abstracts\BackpackCustomCrudController;
use Amplify\System\Cms\Http\Requests\TemplateRequest;
use Amplify\System\Cms\Jobs\ThemeCheckUpdateJob;
use Amplify\System\Cms\Jobs\ThemeUpdateJob;
use Amplify\System\Cms\Models\Footer;
use Amplify\System\Cms\Models\Theme;
use Amplify\System\Cms\Rules\ThemeFile;
use Amplify\System\Cms\Rules\ThemeVersion;
use Amplify\System\Support\ChunkUpload;
use Amplify\System\Support\EnvFile;
use Backpack\CRUD\app\Http\Controllers\Operations\CreateOperation;
use Backpack\CRUD\app\Http\Controllers\Operations\DeleteOperation;
use Backpack\CRUD\app\Http\Controllers\Operations\ListOperation;
use Backpack\CRUD\app\Http\Controllers\Operations\ShowOperation;
use Backpack\CRUD\app\Http\Controllers\Operations\UpdateOperation;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanel;
use Backpack\CRUD\app\Library\CrudPanel\CrudPanelFacade as CRUD;
use Backpack\CRUD\app\Http\Controllers\Operations\FetchOperation;
use Backpack\CRUD\app\Library\Widget;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Prologue\Alerts\Facades\Alert;
use Symfony\Component\Yaml\Yaml;
use Illuminate\Support\Facades\File;

/**
 * Class ThemeCrudController
 *
 * @property-read CrudPanel $crud
 */
class ThemeCrudController extends BackpackCustomCrudController
{
    use CreateOperation;
    use DeleteOperation;
    use FetchOperation;
    use ListOperation;
    use ShowOperation;
    use UpdateOperation {
        update as traitUpdate;
    }

    /**
     * Configure the CrudPanel object. Apply settings to all operations.
     *
     * @return void
     */
    public function setup()
    {
        CRUD::setModel(Theme::class);
        CRUD::setRoute(config('backpack.base.route_prefix') . '/theme');
        CRUD::setEntityNameStrings('theme', 'themes');
    }

    protected function setupCustomRoutes($segment, $routeName, $controller)
    {
        Route::get($segment . '/{theme}/activate', [
            'as' => $routeName . '.activate',
            'uses' => $controller . '@activate',
            'operation' => 'activate',
        ]);

        Route::get($segment . '/install', [
            'as' => $routeName . '.install',
            'uses' => $controller . '@install',
            'operation' => 'install',
        ]);

        Route::post($segment . '/upload', [
            'as' => $routeName . '.chunk-upload',
            'uses' => $controller . '@chunkUpload',
            'operation' => 'chunk-upload',
        ]);

        Route::post($segment . '/sync', [
            'as' => $routeName . '.sync',
            'uses' => $controller . '@sync',
            'operation' => 'sync',
        ]);

        Route::get($segment . '/{theme}/check-update', [
            'as' => $routeName . '.check-update',
            'uses' => $controller . '@checkUpdate',
            'operation' => 'checkUpdate',
        ]);

        Route::get($segment . '/{theme}/upgrade', [
            'as' => $routeName . '.upgrade',
            'uses' => $controller . '@upgrade',
            'operation' => 'upgrade',
        ]);
    }

    /**
     * Define what happens when the List operation is loaded.
     *
     * @see  https://backpackforlaravel.com/docs/crud-operation-list-entries
     *
     * @return void
     */
    protected function setupListOperation()
    {
        CRUD::addButtonFromView('top', 'sync_themes', 'sync_themes');
        CRUD::addButtonFromModelFunction('line', 'check_update', 'checkUpdateButton', 'ending');
        CRUD::addButtonFromModelFunction('line', 'activate', 'activateButton', 'ending');

        CRUD::addColumns([
            [
                'name' => 'id',
                'type' => 'custom_html',
                'value' => function (Theme $model) {
                    return $model->id . (match (true) {
                            $model->is_new == 1 && $model->is_updated == 0 => '<sup class="badge text-danger px-0">New</sup>',
                            $model->is_updated => '<sup class="badge text-warning px-0">Updated</sup>',
                            $model->upgradable && !empty($model->update_info['latest_version']) => "<sup class='badge text-success px-0'>{$model->update_info['latest_version']}<br> available</sup>",
                            default => ''
                        });
                },
            ],
            [
                'name' => 'name',
                'label' => 'Name',
            ],
            [
                'name' => 'author',
                'label' => 'Author',
                'type' => 'custom_html',
                'element' => 'p',
                'class' => 'mb-0',
                'value' => function ($model) {
                    if ($model->author) {
                        return implode("<br>", array_map(function ($author) {

                            if (preg_match('/^([^<>]+)\s*<([^<>\s@]+@[^<>\s@]+\.[^<>\s@]+)>$/', $author, $matches)) {
                                $name = trim($matches[1]);
                                $email = $matches[2];
                                return "<a href='mailto:{$email}'>{$name}</a>";
                            }

                            return $author;

                        }, $model->author));
                    }
                    return 'N/A';
                }
            ],
            [
                'name' => 'is_active',
                'label' => 'Active?',
                'type' => 'boolean',
            ],
            [
                'name' => 'created_at',
                'label' => 'Installed At',
                'type' => 'datetime',
            ],
            [
                'name' => 'updated_at',
                'label' => 'Updated At',
                'type' => 'datetime',
            ]
        ]);

    }

    /**
     * Define what happens when the Create operation is loaded.
     *
     * @see https://backpackforlaravel.com/docs/crud-operation-create
     *
     * @return void
     */
    protected function setupCreateOperation()
    {
        $target_directory = base_path('themes/tmp');

        if (!is_dir($target_directory)) {
            mkdir($target_directory, 0777, true);
        }

        CRUD::setValidation(TemplateRequest::class);

        $this->crud->setCreateView('backend::pages.template.create');
    }

    protected function setupShowOperation()
    {
        CRUD::addButtonFromModelFunction('line', 'check_update', 'checkUpdateButton', 'ending');
        CRUD::addButtonFromModelFunction('line', 'upgrade', 'upgradeButton', 'ending');
        CRUD::addButtonFromModelFunction('line', 'activate', 'activateButton', 'ending');

        $entry = $this->crud->getCurrentEntry();

        if ($entry->is_new) {
            $entry->update(['is_new' => false]);
        }

        Widget::add([
            'type' => 'div',
            'class' => 'row mb-3',
            'content' => [
                [
                    'type' => 'progress',
                    'class' => 'card text-white bg-primary mb-2',
                    'value' => $entry->version,
                    'description' => 'Installed',
                    'hint' => 'The version of theme installed',
                ],
                [
                    'type' => 'progress',
                    'class' => 'card text-white bg-success mb-2',
                    'value' => $entry->upgradable && isset($entry->update_info['latest_version'])
                        ? "{$entry->update_info['latest_version']} <span title='Channel'>({$entry->update_info['channel']})</span>"
                        : $entry->version,
                    'description' => 'Latest',
                    'hint' => $entry->upgradable ? 'The latest version of theme available' : 'This theme is not remotely upgradable',
                ],
                [
                    'type' => 'progress',
                    'class' => 'card text-white bg-warning mb-2',
                    'value' => $this->updateCheckValue($entry),
                    'description' => 'Last Update Check Status',
                    'hint' => $this->updateCheckDescription($entry),
                    'wrapper' => [
                        'class' => 'col-sm-12 col-lg-6',
                    ]
                ]
            ],
        ]);

        CRUD::addColumns([
            [
                'tab' => 'Basic',
                'name' => 'name',
                'label' => 'Name',
            ],
            [
                'tab' => 'Basic',
                'name' => 'slug',
                'label' => 'Code',
            ],
            [
                'tab' => 'Basic',
                'name' => 'author',
                'label' => 'Author',
                'type' => 'custom_html',
                'element' => 'p',
                'class' => 'mb-0',
                'value' => function ($model) {
                    if ($model->author) {
                        return implode("<br>", array_map(function ($author) {

                            if (preg_match('/^([^<>]+)\s*<([^<>\s@]+@[^<>\s@]+\.[^<>\s@]+)>$/', $author, $matches)) {
                                $name = trim($matches[1]);
                                $email = $matches[2];
                                return "<a href='mailto:{$email}'>{$name}</a>";
                            }

                            return $author;

                        }, $model->author));
                    }
                    return 'N/A';
                }
            ],
            [
                'tab' => 'Basic',
                'name' => 'description',
                'label' => 'Description',
                'type' => 'textarea',
            ],
            [
                'tab' => 'Basic',
                'name' => 'is_active',
                'label' => 'Active?',
                'type' => 'boolean',
            ],
            [
                'tab' => 'Basic',
                'name' => 'screenshot',
                'label' => 'Thumbnail',
                'type' => 'image'
            ],
            ...$entry->options,
            [
                'tab' => 'Resources',
                'name' => 'readme',
                'label' => 'README',
                'type' => 'custom_html',
                'value' => function ($model) {
                    if (!$model->readme) {
                        return '';
                    }
                    $filepath = base_path("themes/{$model->slug}/{$model->readme}");
                    if (file_exists($filepath)) {
                        $content = file_get_contents($filepath);
                        return "<div class='markdown-content'>" . \Illuminate\Mail\Markdown::parse($content) . "</div>";
                    }

                    return '';
                }
            ],
            [
                'tab' => 'Resources',
                'name' => 'changelog',
                'label' => 'CHANGELOG',
                'type' => 'custom_html',
                'value' => function ($model) {
                    if (!$model->changelog) {
                        return '';
                    }
                    $filepath = base_path("themes/{$model->slug}/{$model->changelog}");
                    if (file_exists($filepath)) {
                        $content = file_get_contents($filepath);
                        return "<div class='markdown-content'>" . \Illuminate\Mail\Markdown::parse($content) . "</div>";
                    }

                    return '';
                }
            ]
        ]);

        if ($entry->upgradable) {
            CRUD::addColumns([
                [
                    'tab' => 'Update Log',
                    'name' => 'log',
                    'label' => 'Update Log',
                    'type' => 'view',
                    'view' => 'cms::inc.update_log'
                ],
                [
                    'tab' => 'Update Log',
                    'name' => 'update_info',
                    'label' => 'Update Information',
                    'type' => 'json',
                    'wrapper' => [
                        'element' => 'pre',
                        'style' => 'width: 100%; text-wrap: auto; word-wrap: break-word;'
                    ]
                ]
            ]);
        }
    }

    /**
     * Define what happens when the Update operation is loaded.
     *
     * @see https://backpackforlaravel.com/docs/crud-operation-update
     *
     * @return void
     */
    protected function setupUpdateOperation()
    {
        /**
         * @var Theme $theme
         */
        $theme = $this->crud->getCurrentEntry();

        CRUD::addFields($theme->options);

        if ($theme->upgradable) {
            $updateFields = [];
            $config = $theme->config();
            $sourceType = $config['source']['type'] ?? 'github';
            $credentials = $theme->credential[$sourceType] ?? null;

            $updateFields[] = [
                'tab' => 'Update',
                'name' => 'provider',
                'label' => 'Provider',
                'type' => 'text',
                'default' => $sourceType,
                'readonly' => true
            ];

            switch ($sourceType) {
                case 'github':
                    $updateFields[] = [
                        'tab' => 'Update',
                        'name' => $sourceType,
                        'label' => 'Github Personal Access Token',
                        'type' => 'text',
                        'value' => $credentials['token'] ?? '',
                        'hint' => 'N.B: Missing, try to generate a new token if don\'t have <a href="https://github.com/settings/tokens/new" target="_blank">Generate Token</a>'
                    ];
                    break;

                case 'gitlab':
                    $updateFields[] = [
                        'tab' => 'Update',
                        'name' => $sourceType,
                        'label' => 'Gitlab Personal Access Token',
                        'type' => 'text',
                        'value' => $credentials['token'],
                        'hint' => 'N.B: Missing, try to generate a new token if don\'t have <a href="https://gitlab.com/settings/tokens/new" target="_blank">Generate Token</a>'
                    ];
                    break;

            }

            CRUD::addFields($updateFields);
        }
    }

    protected function sync()
    {
        $themes = glob(base_path('themes/*/theme.yaml'));

        if (empty($themes)) {
            return response('No valid theme configurations found');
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
            return response()->json(['error' => $errors]);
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

        return response()->json($report);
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

    public function update(Request $request)
    {
        $theme = $this->crud->getCurrentEntry();

        $options = $theme->options;

        array_walk($options, function (&$option) use ($request) {
            $option['value'] = $request->input($option['name'], $option['value']);
        });

        $theme->options = $options;

        if ($theme->upgradable) {
            $provider = $request->input('provider');

            switch ($provider) {
                case 'github':
                case 'gitlab' :
                    $theme->credential = [$provider => ['token' => $request->input($provider)]];
                    break;
                default:
            }

        }

        $theme->getDirty();

        $theme->save();

        return $this->crud->performSaveAction($this->crud->getCurrentEntry()->getKey());
    }

    public function activate(Theme $theme): RedirectResponse
    {
        try {
            Theme::query()->where('is_active', '=', true)->update(['is_active' => false]);

            // Enable footer for template
            Footer::where('template', $theme->slug)->update(['is_enabled' => true]);

            // Activating template
            if (!$theme->update(['is_active' => true])) {
                throw new \RuntimeException('There\'s been an error. Your theme might not have been activated.');
            }

            (new EnvFile)->set('AMPLIFY_DEFAULT_TEMPLATE', $theme->slug)->save();

            Alert::add('success', "The {$theme->name} theme is activated successfully.")->flash();

        } catch (\Exception $e) {
            Alert::add('error', $e->getMessage())->flash();
        }

        return redirect()->back();
    }

    public function chunkUpload(Request $request)
    {
        return (new ChunkUpload($request))->receive('file', function ($file) {
            $zip = new \ZipArchive;
            if ($zip->open($file) === true) {
                $zip->extractTo(base_path('themes/tmp'));
                $zip->close();

                return [
                    'message' => 'Successfully uploaded.',
                ];
            }

            return [
                'message' => 'Corrupted file.',
            ];
        });
    }

    public function install()
    {
        try {

            throw_if(!file_exists(base_path("themes/tmp/theme.yaml")), 'Uploaded theme missing configuration file.');

            $config = Yaml::parseFile(base_path('themes/tmp/theme.yaml'));

            $validator = $this->verifyConfig($config, 'tmp', true);

            throw_if($validator->fails(), "Invalid Theme Configuration. Error: " . $validator->errors()->first());

            $folder = $config['slug'];

            throw_if(is_dir(base_path("themes/{$folder}")), "Theme folder already exists. Please try again later.");

            throw_if(
                !File::moveDirectory(base_path('themes/tmp'), base_path("themes/{$folder}"), true),
                'The team installation failed because the theme could not be moved.'
            );

            $themeModel = $this->createTheme($config);

            if ($themeModel->upgradable) {
                $checkForUpdate = $this->checkUpdate($themeModel);
            }

            return response()->json([
                'message' => "The {$config['name']} theme installed successfully.",
                'redirect_to' => backpack_url('theme')
            ]);

        } catch (\Throwable $th) {

            File::cleanDirectory(base_path('themes/tmp'));

            return response()->json([
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    private function verifyConfig(array $data = [], string $folder = 'tmp', bool $new = false): \Illuminate\Validation\Validator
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

    private function createTheme(array $config)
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

    /**
     * @throws \Throwable
     */
    public function checkUpdate(Theme $theme)
    {
        if (!$theme->upgradable) {
            Alert::error("{$theme->name} theme doesn't support remote upgrade.")->flash();
            return redirect()->back();
        }

        ThemeCheckUpdateJob::dispatch($theme->id);

        Alert::success("The {$theme->name} theme checking for update is in queue.")->flash();

        return redirect()->back();
    }

    private function updateCheckValue(Theme $entry)
    {
        if (!$entry->upgradable) {
            return 'N/A';
        }

        $updateInfo = $entry->update_info ?? [];

        if (!empty($updateInfo)) {
            if (isset($updateInfo['latest_version'])) {
                return "<b>{$updateInfo['latest_version']}</b> <i class='la la-arrow-left'></i> {$updateInfo['current_version']}";
            } else {
                return 'N/A';
            }
        }

        return $entry->version;
    }

    private function updateCheckDescription(Theme $entry)
    {
        if (!$entry->upgradable) {
            return 'This theme is not remotely upgradable';
        }

        $updateInfo = $entry->update_info ?? [];

        if (empty($updateInfo)) {
            return 'Never has been checked before';
        }

        if (!empty($updateInfo)) {
            return 'Last checked at ' . CarbonImmutable::parse($updateInfo['checked_at'])->format('M d, Y h:i A');
        }

        return $entry->version;
    }

    public function upgrade(Theme $theme)
    {
        if (!$theme->upgradable) {
            Alert::error("{$theme->name} theme doesn't support remote upgrade.")->flash();
            return redirect()->back();
        }

        if (empty($theme->update_info)) {
            Alert::error("{$theme->name} update information. Please run a update check first.")->flash();
            return redirect()->back();
        }
        if (!in_array($theme->update_info['status'], ['available', 'latest'])) {
            Alert::error("{$theme->name} does not have a update release.")->flash();
            return redirect()->back();
        }

        ThemeUpdateJob::dispatch($theme->id);

        Alert::success("The {$theme->name} theme upgrade is in queue.")->flash();

        return redirect()->back();
    }
}
