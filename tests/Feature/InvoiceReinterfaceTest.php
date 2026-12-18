<?php

namespace Tests\Feature;

use App\Http\Controllers\API\InvoiceController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceReinterfaceTest extends TestCase
{
    public static function retryResponses(): array
    {
        return [
            'license check failed' => [['success' => false], 200, 'Invoice could not be sent. Please check the license service and try again.', 'error'],
            'empty response' => [[], 200, 'Invoice service returned an unexpected response. Please try again later.', 'error'],
            'non-json response' => ['<html>Unavailable</html>', 200, 'Invoice service returned an unexpected response. Please try again later.', 'error'],
            'missing message' => [['resultCd' => '910'], 200, 'Invoice service returned an unexpected response. Please try again later.', 'error'],
            'invalid result types' => [['resultCd' => [], 'resultMsg' => []], 200, 'Invoice service returned an unexpected response. Please try again later.', 'error'],
            'http failure' => [['message' => 'Unavailable'], 503, 'Failed to send invoice. HTTP 503.', 'error'],
            'successful invoice' => [['resultCd' => '000', 'resultMsg' => 'Sent'], 200, 'Sent', 'status'],
        ];
    }

    #[DataProvider('retryResponses')]
    public function test_retry_handles_service_responses_without_overwriting_invoice($body, int $status, string $message, string $flashKey): void
    {
        config()->set('app.url', 'https://invoice.test');
        Http::preventStrayRequests();
        Http::fake(['https://invoice.test/*' => Http::response($body, $status)]);

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_id');
            $table->string('customerTPIN');
            $table->string('resultCd');
        });

        try {
            DB::table('sales_invoices')->insert([
                'id' => 1, 'invoice_id' => '1234', 'customerTPIN' => '1234567890', 'resultCd' => '910',
            ]);
            $before = DB::table('sales_invoices')->find(1);
            $response = (new InvoiceController())->reinterfaceInvoice(
                Request::create('/reinterface-invoice', 'POST', ['id' => 1])
            );

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame($message, session($flashKey));
            $this->assertEquals($before, DB::table('sales_invoices')->find(1));
            Http::assertSentCount(1);
        } finally {
            Schema::dropIfExists('sales_invoices');
        }
    }

    public function test_retry_uses_cached_app_url_and_saves_rejected_invoice_result(): void
    {
        // Cached configuration remains available when the environment value is absent.
        config()->set('app.url', 'https://invoice.test/billing/');
        Http::preventStrayRequests();
        Http::fake([
            'https://invoice.test/billing/api/send-invoice*' => Http::response([
                'resultCd' => '910',
                'resultMsg' => str_repeat('Rejected ', 40),
                'resultDt' => '20261218140000',
            ]),
        ]);

        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_id');
            $table->string('customerTPIN');
            $table->string('resultCd')->nullable();
            $table->string('resultMsg')->nullable();
            $table->string('resultDt')->nullable();
            $table->timestamps();
        });

        $originalAppUrl = env('APP_URL');
        try {
            Env::getRepository()->clear('APP_URL');
            $this->assertNull(env('APP_URL'));
            DB::table('sales_invoices')->insert([
                'id' => 1, 'invoice_id' => '1234', 'customerTPIN' => '1234567890',
            ]);

            $response = (new InvoiceController())->reinterfaceInvoice(
                Request::create('/reinterface-invoice', 'POST', ['id' => 1])
            );

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame(str_repeat('Rejected ', 40), session('status'));
            Http::assertSentCount(1);
            Http::assertSent(fn ($request) => $request->method() === 'GET'
                && str_starts_with($request->url(), 'https://invoice.test/billing/api/send-invoice?')
                && $request['InvoiceID'] === '1234'
                && $request['customerTPIN'] === '1234567890');
            $invoice = DB::table('sales_invoices')->find(1);
            $this->assertSame('910', $invoice->resultCd);
            $this->assertSame(substr(str_repeat('Rejected ', 40), 0, 250), $invoice->resultMsg);
            $this->assertSame('20261218140000', $invoice->resultDt);
        } finally {
            if ($originalAppUrl !== null) {
                Env::getRepository()->set('APP_URL', $originalAppUrl);
            }
            Schema::dropIfExists('sales_invoices');
        }
    }
}
