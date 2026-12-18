<?php

namespace Tests\Feature;

use App\Http\Middleware\CheckApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LicenseConfigurationTest extends TestCase
{
    public static function licenseResponses(): array
    {
        return [
            'empty license blocks invoice' => [[], false],
            'license data allows invoice' => [['tpin' => '1234567890'], true],
        ];
    }

    #[DataProvider('licenseResponses')]
    public function test_license_uses_configured_tpin_and_preserves_license_check(array $body, bool $allowed): void
    {
        config()->set('services.license.tpin', '1234567890');
        Http::preventStrayRequests();
        Http::fake(['https://licenses.stepanite.com/api/license' => Http::response($body)]);
        $called = false;

        $response = (new CheckApiResponse())->handle(Request::create('/api/send-invoice'), function () use (&$called) {
            $called = true;
            return response()->json(['sent' => true]);
        });

        $this->assertSame($allowed, $called);
        $this->assertSame($allowed ? ['sent' => true] : ['success' => false], $response->getData(true));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['tpin'] === '1234567890');
    }
}
