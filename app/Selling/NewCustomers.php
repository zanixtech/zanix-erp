<?php

namespace App\Selling;

use App\Metadata\DocumentService;
use App\Models\DocType;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Someone who becomes a customer: a lead that was won (spec §6.9), or a quotation's customer who says yes (spec §6.3). */
final class NewCustomers
{
    public function __construct(private readonly DocumentService $documents) {}

    /**
     * @param  string  $fallbackId  the customer's ID where customers aren't numbered automatically
     * @param  array<string, mixed>  $more  e.g. their email and territory
     */
    public function create(string $name, ?string $phone, bool $company, string $fallbackId, User $user, array $more = []): Document
    {
        $groups = fn () => DB::table('customer_groups')->where('is_group', false);
        $numbered = DB::table('naming_series')->where('doc_type_id', DocType::named('customer')->id)->exists();

        return $this->documents->create(DocType::named('customer'), array_filter([
            'name' => $numbered ? null : $fallbackId,
            'customer_name' => $name, 'party_type' => $company ? 'Company' : 'Individual', 'phone' => $phone,
            'customer_group_id' => $groups()->where('customer_group_name', $company ? 'Commercial' : 'Individual')->value('id') ?? $groups()->orderBy('id')->value('id'),
        ] + $more), $user);
    }
}
