<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class ProductionProxyConfigurationTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_configured_proxy_controls_forwarded_https_host_port_and_client_ip(): void
    {
        $this->setProcessEnvironment('TRUSTED_PROXIES', '10.20.0.5, 10.20.0.7');
        $this->setProcessEnvironment('SESSION_SECURE_COOKIE', 'true');
        $this->setProcessEnvironment('SESSION_COOKIE', 'barvel_session');
        $this->setProcessEnvironment('SESSION_DOMAIN', '');
        $this->refreshApplication();
        $this->registerProxyInspectionRoute();
        $this->assertSame(['10.20.0.5', '10.20.0.7'], config('deployment.trusted_proxies'));

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '10.20.0.5',
            'HTTP_HOST' => 'app.internal',
        ])->withHeaders([
            'X-Forwarded-For' => '198.51.100.27',
            'X-Forwarded-Host' => 'barvel.jcas.tech',
            'X-Forwarded-Port' => '443',
            'X-Forwarded-Proto' => 'https',
        ])
            ->get('/proxy-configuration-test')
            ->assertOk()
            ->assertJsonPath('secure', true)
            ->assertJsonPath('host', 'barvel.jcas.tech')
            ->assertJsonPath('port', 443)
            ->assertJsonPath('ip', '198.51.100.27')
            ->assertJsonPath('url', 'https://barvel.jcas.tech/proxy-configuration-test');

        $cookie = collect($response->headers->getCookies())
            ->first(fn ($cookie) => $cookie->getName() === 'barvel_session');

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertStringNotContainsString('domain=', strtolower((string) $cookie));
        $this->assertTrue($cookie->isHttpOnly());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_forwarded_headers_from_untrusted_peer_are_ignored(): void
    {
        $this->setProcessEnvironment('TRUSTED_PROXIES', '10.20.0.5');
        $this->refreshApplication();
        $this->registerProxyInspectionRoute();

        $this->withServerVariables([
            'REMOTE_ADDR' => '10.20.0.6',
            'HTTP_HOST' => 'app.internal',
        ])->withHeaders([
            'X-Forwarded-For' => '198.51.100.27',
            'X-Forwarded-Host' => 'barvel.jcas.tech',
            'X-Forwarded-Port' => '443',
            'X-Forwarded-Proto' => 'https',
        ])
            ->get('/proxy-configuration-test')
            ->assertOk()
            ->assertJsonPath('secure', false)
            ->assertJsonPath('host', 'localhost')
            ->assertJsonPath('ip', '10.20.0.6');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_proxy_defaults_are_environment_specific(): void
    {
        $this->setProcessEnvironment('TRUSTED_PROXIES', null);
        $this->setProcessEnvironment('APP_ENV', 'production');
        $this->refreshApplication();

        $this->assertSame([], config('deployment.trusted_proxies'));

        $this->setProcessEnvironment('APP_ENV', 'testing');
        $this->refreshApplication();

        $this->assertSame('*', config('deployment.trusted_proxies'));
    }

    private function registerProxyInspectionRoute(): void
    {
        Route::middleware('web')->get('/proxy-configuration-test', function (Request $request) {
            $request->session()->put('proxy-test', true);

            return response()->json([
                'secure' => $request->isSecure(),
                'host' => $request->getHost(),
                'port' => $request->getPort(),
                'ip' => $request->ip(),
                'url' => $request->url(),
            ]);
        });
    }

    private function setProcessEnvironment(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            return;
        }

        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
