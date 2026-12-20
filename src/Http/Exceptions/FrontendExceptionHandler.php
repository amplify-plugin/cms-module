<?php

namespace Amplify\System\Cms\Http\Exceptions;

use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class FrontendExceptionHandler
{
    public function register(Handler $handler): void
    {
        $this->registerReporter($handler);
        $this->registerRenderer($handler);
    }

    /**
     * Register exception reporting.
     */
    protected function registerReporter(Handler $handler): void
    {
        $handler->reportable(function (Throwable $exception) {

            if ($exception instanceof \Illuminate\View\ViewException
                && $previous = $exception->getPrevious()) {
                $exception = $previous;
            }

            $request = request();

            Log::error('Frontend Exception', [
                'exception' => get_class($exception),
                'message' => $exception->getMessage(),
                'code' => $exception->getCode(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),

                'request' => [
                    'method' => $request->method(),
                    'url' => $request->fullUrl(),
                    'route' => $request->route()?->getName(),
                    'ip' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'user_id' => $request->user()?->id,
                    'referer' => $request->header('referer'),
                    'request_id' => $request->header('X-Request-ID')
                        ?? (string)Str::uuid(),
                    'is_ajax' => $request->ajax(),
                    'expects_json' => $request->expectsJson(),
                ],

                'debug' => [
                    'query' => $request->query(),
                    'input' => $request->except([
                        'password',
                        'password_confirmation',
                        'current_password',
                        'token',
                        'access_token',
                        'api_token',
                    ]),
                    'content_type' => $request->header('content-type'),
                    'accept' => $request->header('accept'),
                ],

                'previous_exception' => $exception->getPrevious()
                    ? [
                        'class' => get_class($exception->getPrevious()),
                        'message' => $exception->getPrevious()->getMessage(),
                        'file' => $exception->getPrevious()->getFile(),
                        'line' => $exception->getPrevious()->getLine(),
                    ]
                    : null,

                'trace' => $exception->getTraceAsString(),
            ]);
        });
    }

    /**
     * Register custom theme error rendering.
     */
    protected function registerRenderer(Handler $handler): void
    {
        $handler->renderable(function (Throwable $exception, Request $request) {

            if ($request->ajax() || $request->expectsJson()) {
                return false;
            }

            if ($exception instanceof ValidationException
                || $exception instanceof HttpResponseException) {
                return false;
            }

            try {
                $errorView = theme_view('error');

                $statusCode = $exception instanceof HttpExceptionInterface
                    ? $exception->getStatusCode()
                    : 500;

                if ($exception instanceof \Illuminate\View\ViewException
                    && $previous = $exception->getPrevious()) {
                    $exception = $previous;
                }

                $errorTitle = sprintf("%s: %s. ( File: %s:%d )",
                    get_class($exception),
                    $exception->getMessage(),
                    trim(str_replace(base_path(), "", $exception->getFile()), DIRECTORY_SEPARATOR),
                    $exception->getLine()
                );

                if (empty($errorTitle) || !config('app.debug')) {
                    $errorTitle = 'An internal server error has occurred. If the error persists please contact the administrator.';
                }

                return response()->view($errorView, [
                    'exception' => $exception,
                    'error_number' => $statusCode,
                    'error_title' => $errorTitle,
                ], $statusCode);

            } catch (Throwable $e) {
                Log::error('Theme error rendering failed', [
                    'message' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);

                return false;
            }
        });
    }
}
