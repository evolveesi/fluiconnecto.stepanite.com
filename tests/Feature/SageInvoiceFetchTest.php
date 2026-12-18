<?php

namespace Tests\Feature;

use App\Http\Controllers\API\InvoiceController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SageInvoiceFetchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.sage', [
            'url' => 'http://sage.test/Sage300WebApi/v1.0/-/ZMDAT',
            'user' => 'test-user',
            'password' => 'test-password',
            'timeout' => 300,
        ]);
    }

    public function test_sage_timeout_returns_a_readable_service_error(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Operation timed out');
        });

        $this->getJson('/check-sage-uninterfaced-invoices')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Sage did not respond in time. Please try again later.');
    }

    public function test_send_invoice_authenticates_with_configured_sage_credentials_when_environment_is_absent(): void
    {
        Http::preventStrayRequests();
        Http::fake(['sage.test/*' => Http::response([
            'InvoiceNumber' => 'TEST-1234',
            'InvoiceDetails' => [],
        ])]);

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('tinNumber');
            $table->string('branchCode');
            $table->string('baseUrl');
            $table->boolean('is_tax_exclusive');
        });

        $originalEnvironment = [];
        try {
            foreach (['SAGE_URL', 'SAGE_USER', 'SAGE_PASSWORD'] as $key) {
                $originalEnvironment[$key] = env($key);
                Env::getRepository()->clear($key);
                $this->assertNull(env($key));
            }
            DB::table('settings')->insert([
                'id' => 1, 'tinNumber' => '1234567890', 'branchCode' => '000',
                'baseUrl' => 'https://tax.test/', 'is_tax_exclusive' => true,
            ]);

            // An empty split stops before any invoice is saved or submitted to ZRA.
            $response = (new InvoiceController())->sendInvoice(Request::create('/api/send-invoice', 'GET', [
                'InvoiceID' => '1234', 'splitCounter' => 1,
            ]));

            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame('Split invoice batch has no line items.', $response->getData(true)['resultMsg']);
            Http::assertSentCount(1);
            Http::assertSent(fn ($request) => $request->url() === 'http://sage.test/Sage300WebApi/v1.0/-/ZMDAT/OE/OEInvoices(1234)'
                && $request->hasHeader('Authorization', 'Basic ' . base64_encode('test-user:test-password')));
        } finally {
            foreach ($originalEnvironment as $key => $value) {
                if ($value !== null) {
                    Env::getRepository()->set($key, $value);
                }
            }
            Schema::dropIfExists('settings');
        }
    }

    public function test_sage_http_error_returns_a_gateway_error(): void
    {
        Http::fake(['sage.test/*' => Http::response('Unavailable', 503)]);

        $this->getJson('/check-sage-uninterfaced-invoices')
            ->assertStatus(502)
            ->assertJsonPath('success', false);
    }

    public function test_empty_invoice_list_completes_without_interfacing(): void
    {
        Http::fake(['sage.test/*' => Http::response(['value' => []], 200)]);

        $this->getJson('/check-sage-uninterfaced-invoices')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('processed', 0);
    }
}
