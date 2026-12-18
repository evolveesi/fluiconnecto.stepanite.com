<?php

namespace App\Support;

class InvoiceItemName
{
    public static function fromDetail(array $detail, int $lineNumber): string
    {
        $description = trim(preg_replace('/[^a-zA-Z0-9 ]/', '', (string) ($detail['Description'] ?? '')));

        if ($description !== '') {
            return $description;
        }

        $itemCode = trim((string) ($detail['Item'] ?? ''));

        return $itemCode !== '' ? $itemCode : 'Invoice item ' . $lineNumber;
    }
}
