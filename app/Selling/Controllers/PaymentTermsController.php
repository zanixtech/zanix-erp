<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/** Payment terms (spec §6.1): portions of the invoice due so many days after it; they add up to 100%. */
class PaymentTermsController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $total = '0';
        foreach ($data['terms'] ?? [] as $i => $row) {
            if (! Decimal::is($row['invoice_portion'] ?? null) || bccomp((string) $row['invoice_portion'], '0', 9) <= 0) {
                $errors["terms.{$i}.invoice_portion"] = __('Row :n: the portion must be more than 0%.', ['n' => $i + 1]);
            }
            if ((int) ($row['credit_days'] ?? 0) < 0) {
                $errors["terms.{$i}.credit_days"] = __('Row :n: days can\'t be negative.', ['n' => $i + 1]);
            }
            $total = bcadd($total, Decimal::is($row['invoice_portion'] ?? null) ? (string) $row['invoice_portion'] : '0', 9);
        }
        if (! $errors && bccomp($total, '100', 9) !== 0) {
            $errors['terms'] = __('The portions add up to :total%; they must add up to 100%.', ['total' => rtrim(rtrim($total, '0'), '.')]);
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
