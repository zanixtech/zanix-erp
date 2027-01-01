<?php

namespace Tests\Feature\Metadata;

use App\Models\DocType;

/** The quick lookup by name must answer like the full one (found 2027-01-01: it said "no fields", silently). */
class DocTypeLookupTest extends MetadataTestCase
{
    public function test_a_doc_type_looked_up_quickly_knows_its_fields(): void
    {
        $this->assertSame(DocType::named('customer')->fields->pluck('fieldname')->all(), DocType::byName('customer')->fields->pluck('fieldname')->all());
        $this->assertNotNull(DocType::byName('customer')->field('customer_name'));
    }
}
