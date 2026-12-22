<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Guards against the most common way an API gets breached: someone adds a
 * route and forgets the middleware. Every write route must be throttled and
 * signed-in-only unless it is on the short public list below, and every
 * route behind a permission must refuse a plain Fan. Admin pages must all
 * sit behind the super-admin middleware.
 */
class RouteSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** Write routes anyone may call (each has its own strict throttle). */
    private const PUBLIC_WRITES = [
        'api/v1/auth/register', 'api/v1/auth/login', 'api/v1/auth/google',
        'api/v1/auth/forgot', 'api/v1/auth/reset', 'api/v1/scoring/verify',
    ];

    /** Write routes any signed-in account may call (their own account / vote). */
    private const ACCOUNT_WRITES = [
        'api/v1/auth/logout', 'api/v1/auth/me', 'api/v1/auth/password', 'api/v1/auth/phone',
        'api/v1/poll/{poll}/vote', 'api/v1/polls/{poll}/vote',
    ];

    /** @return Route[] */
    private function apiWrites(): array
    {
        return array_values(array_filter(
            RouteFacade::getRoutes()->getRoutes(),
            fn (Route $r) => str_starts_with($r->uri(), 'api/')
                && array_diff($r->methods(), ['GET', 'HEAD', 'OPTIONS']) !== []
        ));
    }

    private function mw(Route $r): array
    {
        return RouteFacade::gatherRouteMiddleware($r);
    }

    private function has(Route $r, string $needle): bool
    {
        foreach ($this->mw($r) as $m) {
            if (is_string($m) && str_contains($m, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function url(Route $r): string
    {
        return '/'.preg_replace('/\{[^}]+\}/', '1', $r->uri());
    }

    private function method(Route $r): string
    {
        return strtolower(array_values(array_diff($r->methods(), ['GET', 'HEAD', 'OPTIONS']))[0]);
    }

    #[Test]
    public function every_write_route_is_throttled_and_protected_or_explicitly_public(): void
    {
        $this->assertNotEmpty($this->apiWrites());

        foreach ($this->apiWrites() as $r) {
            $name = implode('|', $r->methods()).' '.$r->uri();

            $this->assertTrue($this->has($r, 'ThrottleRequests'), "$name has no throttle");

            if (in_array($r->uri(), self::PUBLIC_WRITES, true)) {
                continue;
            }

            $this->assertTrue($this->has($r, 'Authenticate:sanctum'), "$name is not behind auth:sanctum");
            $this->assertTrue($this->has($r, 'AppSession'), "$name skips the app session check (inactive users)");

            if (! in_array($r->uri(), self::ACCOUNT_WRITES, true)) {
                $this->assertTrue($this->has($r, 'CheckPermission'), "$name has no permission check");
            }
        }
    }

    #[Test]
    public function guests_get_401_on_every_protected_write_route(): void
    {
        foreach ($this->apiWrites() as $r) {
            if (in_array($r->uri(), self::PUBLIC_WRITES, true)) {
                continue;
            }

            $this->withHeaders(['X-App-Version' => '9.9.9'])
                ->json($this->method($r), $this->url($r), [])
                ->assertStatus(401);
        }
    }

    #[Test]
    public function fans_get_403_on_every_permission_route(): void
    {
        $fan = $this->userWithRole('fan');

        foreach ($this->apiWrites() as $r) {
            if (! $this->has($r, 'CheckPermission')) {
                continue;
            }

            $res = $this->asApp($fan)->json($this->method($r), $this->url($r), []);
            $this->assertSame(403, $res->status(), $r->uri().' let a Fan through ('.$res->status().')');
            $this->app['auth']->forgetGuards();
        }
    }

    #[Test]
    public function every_admin_page_is_super_admin_only(): void
    {
        $open = ['admin/auth/{hash}', 'admin/auth/logout'];  // hidden login URL; CSRF-protected logout

        foreach (RouteFacade::getRoutes()->getRoutes() as $r) {
            if (! str_starts_with($r->uri(), 'admin') || in_array($r->uri(), $open, true)) {
                continue;
            }

            $this->assertTrue($this->has($r, 'AdminMiddleware'), $r->uri().' is not behind the admin middleware');
        }
    }
}
