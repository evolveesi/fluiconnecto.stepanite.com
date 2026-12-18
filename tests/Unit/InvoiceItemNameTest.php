<?php

namespace Tests\Unit;

use App\Support\InvoiceItemName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceItemNameTest extends TestCase
{
    public static function itemNames(): array
    {
        return [
            'normal description' => [['Description' => '  Hydraulic Hose  ', 'Item' => 'HOSE-01'], 'Hydraulic Hose'],
            'punctuation sanitized' => [['Description' => 'Hose, 1/4"', 'Item' => 'HOSE-01'], 'Hose 14'],
            'empty description' => [['Description' => '', 'Item' => 'HOSE-01'], 'HOSE-01'],
            'null description' => [['Description' => null, 'Item' => 'HOSE-01'], 'HOSE-01'],
            'missing description' => [['Item' => 'HOSE-01'], 'HOSE-01'],
            'whitespace description' => [['Description' => " \t\r\n ", 'Item' => ' HOSE-01 '], 'HOSE-01'],
            'description stripped to blank' => [['Description' => '/// ***', 'Item' => 'HOSE-01'], 'HOSE-01'],
            'missing description and code' => [[], 'Invoice item 47'],
            'blank description and code' => [['Description' => ' ', 'Item' => " \t"], 'Invoice item 47'],
            'zero is a valid name' => [['Description' => '0', 'Item' => 'HOSE-01'], '0'],
        ];
    }

    #[DataProvider('itemNames')]
    public function test_invoice_item_names_are_nonblank_and_use_available_item_data(array $detail, string $expected): void
    {
        $name = InvoiceItemName::fromDetail($detail, 47);

        $this->assertSame($expected, $name);
        $this->assertNotSame('', trim($name));
    }
}
