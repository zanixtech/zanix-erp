<?php

namespace App\Selling\Controllers;

use App\Metadata\DocumentController;
use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Customers (spec §6.3), with a credit limit per company: a number, or unlimited. */
class CustomerController extends DocumentController
{
    public function validate(array $data, ?Document $existing): void
    {
        $errors = [];
        $seen = [];
        foreach ($data['credit_limits'] ?? [] as $i => $row) {
            $company = (int) ($row['company_id'] ?? 0);
            if (isset($seen[$company])) {
                $errors["credit_limits.{$i}.company_id"] = __('Row :n: this company already has a limit in row :first.', ['n' => $i + 1, 'first' => $seen[$company]]);
            }
            $seen[$company] = $i + 1;
            if (is_numeric($row['credit_limit'] ?? null) && bccomp((string) $row['credit_limit'], '0', 3) < 0) {
                $errors["credit_limits.{$i}.credit_limit"] = __('Row :n: a credit limit can\'t be negative (leave it empty for unlimited).', ['n' => $i + 1]);
            }
        }

        if (filled($data['linked_supplier_id'] ?? null)) {
            $other = DB::table('customers')->where('linked_supplier_id', $data['linked_supplier_id'])->when($existing, fn ($q) => $q->where('id', '!=', $existing->getKey()))->value('customer_name');
            if ($other) {
                $errors['linked_supplier_id'] = __('This supplier is already linked to customer :customer. A supplier can be linked to one customer only.', ['customer' => $other]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
