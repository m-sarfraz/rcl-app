<?php

use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin'       => \App\Http\Middleware\AdminMiddleware::class,
            'permission'  => \App\Http\Middleware\CheckPermission::class,
            'app.session' => \App\Http\Middleware\AppSession::class,
            'app.version' => \App\Http\Middleware\RequireAppVersion::class,
            'idempotent'  => \App\Http\Middleware\Idempotent::class,
        ]);

        /* The mobile app is a different origin — CORS must run before anything else. */
        $middleware->api(prepend: [
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        $middleware->api(append: [
            \App\Http\Middleware\SetLocale::class,
        ]);

        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        /*
         | Refuse old apps, inactive accounts and missing permissions BEFORE
         | route-model binding: otherwise a Fan probing /scoring/matches/123
         | learns from 404-vs-403 which ids exist.
         */
        $bindings = \Illuminate\Routing\Middleware\SubstituteBindings::class;
        $middleware->prependToPriorityList($bindings, \App\Http\Middleware\RequireAppVersion::class);
        $middleware->prependToPriorityList($bindings, \App\Http\Middleware\AppSession::class);
        $middleware->prependToPriorityList($bindings, \App\Http\Middleware\CheckPermission::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         | Everything under /api/* answers in the ApiResponse envelope, whatever
         | blew up. Without this Laravel renders HTML for anything that is not a
         | ValidationException, and the mobile client sees an unparseable body.
         */
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return match (true) {
                // Code that already built its reply (abort(response()), guards).
                $e instanceof \Illuminate\Http\Exceptions\HttpResponseException => $e->getResponse(),

                $e instanceof ValidationException => ApiResponse::error(
                    collect($e->errors())->flatten()->first() ?: 'The given data was invalid.',
                    $e->status, $e->errors(), $e->status === 429 ? 'rate_limited' : 'validation_failed'
                ),

                // Stale edit / still in use / scoring started. `data` carries the
                // record as it is now so the app can show it and let the user retry.
                $e instanceof \App\Manage\ManageConflict => tap(
                    ApiResponse::error($e->getMessage(), 409, [], $e->errorCode),
                    fn ($r) => $r->setData(array_merge($r->getData(true), ['data' => $e->current]))
                ),

                $e instanceof AuthenticationException => ApiResponse::error(
                    'Unauthenticated.', 401, [], 'unauthenticated'
                ),

                $e instanceof AuthorizationException => ApiResponse::error(
                    $e->getMessage() ?: 'This action is unauthorized.', 403, [], 'forbidden'
                ),

                $e instanceof ModelNotFoundException => ApiResponse::error(
                    'Resource not found.', 404, [], 'not_found'
                ),

                $e instanceof NotFoundHttpException => ApiResponse::error(
                    'Endpoint not found.', 404, [], 'not_found'
                ),

                $e instanceof TooManyRequestsHttpException => ApiResponse::error(
                    'Too many attempts. Please slow down.', 429, [], 'rate_limited'
                ),

                $e instanceof HttpExceptionInterface => ApiResponse::error(
                    $e->getMessage() ?: 'Request failed.', $e->getStatusCode(), [], 'http_error'
                ),

                default => ApiResponse::error(
                    config('app.debug') ? $e->getMessage() : 'Something went wrong on our end.',
                    500,
                    config('app.debug')
                        ? ['exception' => $e::class, 'file' => $e->getFile(), 'line' => $e->getLine()]
                        : [],
                    'server_error'
                ),
            };
        });
    })->create();
