<?php

namespace Tests\Feature\Metadata;

use App\Metadata\DocumentAction;
use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Validation\ValidationException;

/** Business rules of the test-only "test_order" doc type. */
class TestOrderController extends DocumentController
{
    /** @var list<string> hooks called, in order */
    public static array $calls = [];

    /** @var list<DocumentAction> buttons a test adds to the document page */
    public static array $actions = [];

    public function actions(): array
    {
        return static::$actions;
    }

    public function prepare(array $data): array
    {
        if (! empty($data['items'])) {
            $total = '0';
            foreach ($data['items'] as $i => $row) {
                if (! is_numeric($row['qty'] ?? null) || ! is_numeric($row['rate'] ?? null)) {
                    continue;
                }
                $amount = bcmul((string) $row['qty'], (string) $row['rate'], 3);
                $data['items'][$i]['amount'] = $amount;
                $total = bcadd($total, $amount, 3);
            }
            $data['amount'] = $total;
        }

        return $data;
    }

    public function beforeSubmit(Document $document): void
    {
        static::$calls[] = 'beforeSubmit';

        if ($document->customer_name === 'Blocked customer') {
            throw ValidationException::withMessages(['customer_name' => 'Blocked customer is over their credit limit.']);
        }
    }

    public function onSubmit(Document $document): void
    {
        static::$calls[] = 'onSubmit';
    }

    public function beforeCancel(Document $document): void
    {
        static::$calls[] = 'beforeCancel';
    }

    public function onCancel(Document $document): void
    {
        static::$calls[] = 'onCancel';
    }
}
