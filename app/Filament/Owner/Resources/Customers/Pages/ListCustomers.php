<?php

namespace App\Filament\Owner\Resources\Customers\Pages;

use App\Filament\Owner\Resources\Customers\CustomerResource;
use Filament\Resources\Pages\ListRecords;

class ListCustomers extends ListRecords
{
    protected static string $resource = CustomerResource::class;
}
