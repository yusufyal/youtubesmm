<?php

namespace Tests\Feature\Retapays;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PaymentsReferenceIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_payments_reference_is_indexed(): void
    {
        $this->assertTrue(Schema::hasIndex('payments', ['reference']));
    }
}
