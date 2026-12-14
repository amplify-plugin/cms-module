<?php

namespace Amplify\System\Cms;

use Amplify\System\Cms\Models\MegaMenu;
use Amplify\System\Cms\Models\Menu;
use Amplify\System\Cms\Models\Theme;
use Amplify\System\Cms\Observers\MegaMenuObserver;
use Amplify\System\Cms\Observers\MenuObserver;
use Amplify\System\Cms\Traits\HasBackendMenu;
use Backpack\CRUD\ViewNamespaces;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class CmsServiceProvider extends ServiceProvider
{
    use HasbackendMenu;

    /**
     * Register any package services.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/cms.php',
            'amplify.cms'
        );

        $this->app->register(WidgetProvider::class);

        if (!$this->app->runningInConsole()) {
        $this->registerFrontendErrorViews();
        }
    }

    /**
     * Perform post-registration booting of services.
     *
     * @return void
     */
    public function boot()
    {
        Menu::observe(MenuObserver::class);

        MegaMenu::observe(MegaMenuObserver::class);

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'cms');

        ViewNamespaces::addFor('buttons', 'cms::buttons');

        $this->loadViewsFrom(base_path('themes'), 'theme');

        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->loadTemplateConfiguration();

        $this->registerBackendMenu();
    }

    private function loadTemplateConfiguration(): void
    {

        if (Schema::hasTable('templates')) {
            //Load All Configs to Config system from DB
            Theme::all()->each(function (Theme $template) {
                if ($template->is_active == true) {
                    Config::set('amplify.cms.default', $template->slug);
                }
                Config::set("amplify.cms.themes.{$template->slug}",
                    Arr::only($template->toArray(),
                        ['name', 'slug', 'version', 'layout', 'asset', 'description', 'readme', 'changelog', 'options']
                    )
                );
            });
        }
    }

    private function registerFrontendErrorViews()
    {
        // register the backpack error when the exception handler is resolved from the container
        $this->callAfterResolving(ExceptionHandler::class, function (\Illuminate\Foundation\Exceptions\Handler $handler) {
            if (Str::startsWith(request()->path(), config('backpack.base.route_prefix'))) {
                return;
            }

            $handler->renderable(function (\Throwable $exception, \Illuminate\Http\Request $request) {

                // skip rendering the theme error view for ajax requests
                if ($request->ajax() || $request->expectsJson()) {
                    return false;
                }

                // skip rendering the theme error view for validation exceptions
                if ($exception instanceof \Illuminate\Validation\ValidationException
                    || $exception instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                    return false;
                }

                try {
                    $errorView = theme_view('error');

                    $statusCode = $exception instanceof HttpExceptionInterface
                        ? $exception->getStatusCode()
                        : 500;

                    $errorTitle = $exception->getMessage();

                    if(empty($errorTitle) || !config('app.debug')) {
                        $errorTitle = 'An internal server error has occurred. If the error persists please contact the administrator.';
                    }

                    return response()->view($errorView, [
                        'exception' => $exception,
                        'error_number' => $statusCode,
                        'error_title' => $errorTitle,
                    ], $statusCode);

                } catch (\Throwable $e) {
                    logger()->error($e);
                    return false;
                }
            });

        });
    }
}
