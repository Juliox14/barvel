<?php

use App\Http\Middleware\EnsureCustomerEmailVerified;
use App\Http\Middleware\EnsurePasswordCurrent;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureSingleDeviceSession;
use App\Http\Middleware\EnsureTenantMembership;
use App\Http\Middleware\EnsureTwoFactor;
use App\Http\Middleware\EnsureUserHasRole;
use App\Models\User;
use App\Support\CustomerAuthContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

ResetPassword::createUrlUsing(static fn (User $user, string $token): string => app(CustomerAuthContext::class)->passwordResetUrl($user, $token));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'tenant.member' => EnsureTenantMembership::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'customer.verified' => EnsureCustomerEmailVerified::class,
        ]);
        $middleware->appendToGroup('web', EnsureSingleDeviceSession::class);
        $middleware->appendToGroup('web', EnsureTwoFactor::class);
        $middleware->appendToGroup('web', EnsurePasswordCurrent::class);
        $trustedProxyHeaders = Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO;

        $middleware->trustProxies(headers: $trustedProxyHeaders);
        app()->bind(TrustProxies::class, static fn (): TrustProxies => new class($trustedProxyHeaders) extends TrustProxies
        {
            public function __construct(private readonly int $trustedProxyHeaders) {}

            protected function proxies(): array|string|null
            {
                return config('deployment.trusted_proxies');
            }

            protected function headers(): int
            {
                return $this->trustedProxyHeaders;
            }
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'code', 'recovery_code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
