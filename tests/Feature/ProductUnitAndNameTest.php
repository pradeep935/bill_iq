<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\SalesService;
use ReflectionMethod;
use Tests\TestCase;

class ProductUnitAndNameTest extends TestCase
{
    public function test_a_bill_prints_the_full_name_when_the_description_is_only_its_first_letters(): void
    {
        $print = new ReflectionMethod(SalesService::class, 'printName');
        $name = fn (string $name, ?string $description) => $print->invoke(null, new Product(['name' => $name, 'invoice_description' => $description]));

        $this->assertSame('Crepe Tissue Roll', $name('Crepe Tissue Roll', 'C'));
        $this->assertSame('Khapli Atta', $name('Khapli Atta', ''));
        $this->assertSame('Tissue 2ply for hotels', $name('Crepe Tissue Roll', 'Tissue 2ply for hotels'));
        $this->assertSame('A2', $name('A2', 'A2'));
    }
}
