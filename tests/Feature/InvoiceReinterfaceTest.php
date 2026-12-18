<?php

namespace Tests\Feature;

use App\Http\Controllers\API\InvoiceController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Mockery;
use Tests\TestCase;

class InvoiceReinterfaceTest extends TestCase
{
    public static function retryFailures(): array
    {
        $timeoutMessage = 'An invoice service timed out or could not connect. Check the invoice status before retrying.';

        return [
            'license denied' => ['denied', 'Invoice could not be sent. Please check the license service and try again.'],
            'license timeout' => ['license-timeout', $timeoutMessage],
            'invoice timeout' => ['invoice-timeout', $timeoutMessage],
            'no invoice response' => ['no-response', 'Failed to send invoice. HTTP 502.'],
        ];
    }

    #[DataProvider('retryFailures')]
    public function test_retry_preserves_license_check_and_handles_timeouts_without_resending(string $failure, string $message): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($failure) {
            $this->assertSame('https://licenses.stepanite.com/api/license', $request->url());
            if ($failure === 'license-timeout') {
                throw new ConnectionException('Operation timed out');
            }
            return Http::response($failure === 'denied' ? [] : [['status' => 1]]);
        });
        $controller = Mockery::mock(InvoiceController::class)->makePartial();
        if (in_array($failure, ['denied', 'license-timeout'], true)) {
            $controller->shouldNotReceive('sendInvoice');
        } elseif ($failure === 'invoice-timeout') {
            $controller->shouldReceive('sendInvoice')->once()->andThrow(new ConnectionException('Operation timed out'));
        } else {
            $controller->shouldReceive('sendInvoice')->once()->andReturnNull();
        }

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
            $response = $controller->reinterfaceInvoice(Request::create('/reinterface-invoice', 'POST', ['id' => 1]));

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame($message, session('error'));
            $this->assertEquals($before, DB::table('sales_invoices')->find(1));
        } finally {
            Schema::dropIfExists('sales_invoices');
        }
    }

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
        Http::fake(['https://licenses.stepanite.com/api/license' => Http::response([['status' => 1]])]);
        $controller = Mockery::mock(InvoiceController::class)->makePartial();
        $controller->shouldReceive('sendInvoice')->once()->withArgs(fn ($request) =>
            $request->query('InvoiceID') === '1234' && $request->query('customerTPIN') === '1234567890'
        )->andReturn(is_array($body) ? response()->json($body, $status) : response($body, $status));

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
            $response = $controller->reinterfaceInvoice(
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

    public function test_retry_sends_locally_without_app_url_and_saves_rejected_invoice_result(): void
    {
        config()->set('app.url', '');
        Http::preventStrayRequests();
        Http::fake(['https://licenses.stepanite.com/api/license' => Http::response([['status' => 1]])]);
        $controller = Mockery::mock(InvoiceController::class)->makePartial();
        $controller->shouldReceive('sendInvoice')->once()->withArgs(fn ($request) =>
            $request->method() === 'GET' && $request->query('InvoiceID') === '1234'
            && $request->query('customerTPIN') === '1234567890'
        )->andReturn(response()->json([
                'resultCd' => '910',
                'resultMsg' => str_repeat('Rejected ', 40),
                'resultDt' => '20261218140000',
            ]));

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

            $response = $controller->reinterfaceInvoice(
                Request::create('/reinterface-invoice', 'POST', ['id' => 1])
            );

            $this->assertSame(302, $response->getStatusCode());
            $this->assertSame(str_repeat('Rejected ', 40), session('status'));
            Http::assertSentCount(1);
            Http::assertSent(fn ($request) => $request->url() === 'https://licenses.stepanite.com/api/license');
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
