<?php

namespace Tests\Feature;

use App\Exceptions\MissingPackagingException;
use App\Exceptions\SaleException;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Models\ApiToken;
use App\Models\Customer;
use App\Models\Depot;
use App\Models\PackagingType;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\CatalogueImporter;
use App\Services\CatalogueImportFailed;
use App\Services\PackagingService;
use App\Services\SaleService;
use App\Services\StockService;
use App\Support\CurrentTenant;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class CatalogueImportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        $this->actingAs($this->ownerOf($this->tenant));
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function importFixture(): array
    {
        return app(CatalogueImporter::class)->import(CatalogueImporter::parseCsv(file_get_contents(base_path('tests/fixtures/catalogue-majestic.csv'))));
    }

    private function unit(string $product, string $unit): ProductUnit
    {
        return Product::where('name', $product)->firstOrFail()->units()->where('name', $unit)->firstOrFail();
    }

    public function test_majestic_catalogue_imports_with_crates_half_crates_and_empties(): void
    {
        $report = $this->importFixture();

        $this->assertSame([], $report['errors']);
        $this->assertSame(9, PackagingType::count());
        $this->assertSame(3, Supplier::count());
        $this->assertGreaterThan(15, Customer::count());

        $crate = $this->unit('33 Export', 'Casier');
        $this->assertSame([12, 8000], [$crate->factor, $crate->price]);
        $this->assertSame([6, 4000], [$this->unit('33 Export', 'Demi-casier')->factor, $this->unit('33 Export', 'Demi-casier')->price]);
        $this->assertFalse($this->unit('33 Export', 'Bouteille')->is_active, 'unité de base créée, non vendue');
        $this->assertSame([24, 15600], [$this->unit('Petite Guinness', 'Casier')->factor, $this->unit('Petite Guinness', 'Casier')->price]);

        $required = app(PackagingService::class)->required([[$this->unit('33 Export', 'Demi-casier')->id, 1]]);
        $this->assertSame([PackagingType::where('code', 'BV65-SABC')->value('id') => 6], $required);
        $this->assertSame([], app(PackagingService::class)->required([[$this->unit('Vimto 1L', 'Pack')->id, 3]]));
    }

    public function test_reimport_updates_instead_of_duplicating(): void
    {
        $this->importFixture();
        $products = Product::count();
        $units = ProductUnit::count();

        $report = $this->importFixture();

        $this->assertSame($products, Product::count());
        $this->assertSame($units, ProductUnit::count());
        $this->assertArrayNotHasKey('produits', $report['created']);
    }

    public function test_an_error_cancels_the_whole_import(): void
    {
        try {
            app(CatalogueImporter::class)->import([
                ['type' => 'produit', 'nom' => 'Bière A', 'conditionnement' => 'Casier', 'facteur' => '12', 'prix' => '8000'],
                ['type' => 'produit', 'nom' => 'Bière B', 'conditionnement' => 'Casier', 'facteur' => '12', 'prix' => '8000', 'vides' => 'INCONNU:12'],
            ]);
            $this->fail('Import accepté malgré une erreur');
        } catch (CatalogueImportFailed $e) {
            $this->assertStringContainsString('Bière B', $e->getMessage());
        }
        $this->assertSame(0, Product::count());
    }

    public function test_product_without_sale_price_can_be_bought_but_not_sold(): void
    {
        $this->importFixture();
        $depot = Depot::firstOrFail();
        $pack = $this->unit('Youzou 1L', 'Pack');
        app(StockService::class)->receive($depot, $pack->product, 60, 525);
        $this->openCash();

        $this->expectException(SaleException::class);
        app(SaleService::class)->create(['depot_id' => $depot->id, 'lines' => [['product_unit_id' => $pack->id, 'quantity' => 1]]]);
    }

    public function test_half_crate_sale_requires_six_empty_bottles(): void
    {
        $this->importFixture();
        $depot = Depot::firstOrFail();
        $half = $this->unit('33 Export', 'Demi-casier');
        app(StockService::class)->receive($depot, $half->product, 24, 588);
        $this->openCash();
        $cash = PaymentAccount::where('kind', 'cash')->firstOrFail();

        $sale = app(SaleService::class)->create(['depot_id' => $depot->id, 'empties_returned' => true,
            'lines' => [['product_unit_id' => $half->id, 'quantity' => 1]], 'payments' => [['payment_account_id' => $cash->id, 'amount' => 4000]]]);
        $this->assertSame(4000, $sale->total);
        $this->assertSame(6, app(PackagingService::class)->available($depot, PackagingType::where('code', 'BV65-SABC')->firstOrFail()));

        $this->expectException(MissingPackagingException::class);
        app(SaleService::class)->create(['depot_id' => $depot->id, 'empties_returned' => false,
            'lines' => [['product_unit_id' => $half->id, 'quantity' => 1]], 'payments' => [['payment_account_id' => $cash->id, 'amount' => 4000]]]);
    }

    public function test_import_from_the_panel_and_the_api(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);
        $file = UploadedFile::fake()->createWithContent('catalogue.csv', file_get_contents(base_path('tests/fixtures/catalogue-majestic.csv')));

        Livewire::test(ListProducts::class)->callAction('import', ['file' => $file])->assertHasNoActionErrors();
        $this->assertTrue(Product::where('name', 'Kadji Beer')->exists());

        [, $token] = ApiToken::issue($this->ownerOf($this->tenant), 'Claude');
        app(CurrentTenant::class)->set(null);
        $this->withHeaders(['Authorization' => "Bearer $token", 'Idempotency-Key' => 'cat-1'])
            ->postJson('/api/v1/catalogue/import', ['rows' => [['type' => 'produit', 'nom' => 'Harp', 'conditionnement' => 'Casier', 'facteur' => 12, 'prix' => 8000]]])
            ->assertOk()->assertJsonPath('created.produits', 1);
    }
}
