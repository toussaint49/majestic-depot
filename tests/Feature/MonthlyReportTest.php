<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Models\ApiToken;
use App\Models\Customer;
use App\Models\Depot;
use App\Models\PackagingType;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Tenant;
use App\Services\ExpenseService;
use App\Services\MonthlyReport;
use App\Services\SaleService;
use App\Services\StockService;
use App\Support\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonthlyReportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private ProductUnit $crate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        $this->tenant->update(['require_cash_session' => false]);
        app(CurrentTenant::class)->set($this->tenant);
        $this->actingAs($this->ownerOf($this->tenant));

        $crateType = PackagingType::create(['name' => 'Casier 12 SABC', 'code' => 'CA12-SABC', 'unit_value' => 3600]);
        $beer = Product::create(['name' => '33 Export', 'reference' => 'EXP65C']);
        $beer->units()->create(['name' => 'Bouteille', 'factor' => 1, 'price' => 0, 'is_active' => false]);
        $this->crate = $beer->units()->create(['name' => 'Casier', 'factor' => 12, 'price' => 8000]);
        $this->crate->packagings()->create(['packaging_type_id' => $crateType->id, 'quantity' => 1]);
        app(StockService::class)->receive(Depot::first(), $beer, 240, 550); // 6 600 F le casier

        $cash = PaymentAccount::where('kind', 'cash')->firstOrFail();
        $customer = Customer::create(['name' => 'Bar La Joie']);
        app(SaleService::class)->create([
            'depot_id' => Depot::first()->id, 'customer_id' => $customer->id, 'empties_returned' => true,
            'lines' => [['product_unit_id' => $this->crate->id, 'quantity' => 10]],
            'payments' => [['payment_account_id' => $cash->id, 'amount' => 80000]],
        ]);
        app(ExpenseService::class)->create(['depot_id' => Depot::first()->id, 'category' => 'salaires', 'amount' => 7000, 'payment_account_id' => $cash->id]);
        app(StockService::class)->issue(Depot::first(), $beer, 12, StockMovementType::Loss, reason: 'Casier tombé');
    }

    public function test_net_profit_is_margin_minus_expenses_minus_breakage(): void
    {
        $r = app(MonthlyReport::class)->compute(now()->startOfMonth(), now()->endOfMonth());

        $this->assertSame(80000, $r['revenue']);
        $this->assertSame(66000, $r['cost_of_sales']);
        $this->assertSame(14000, $r['gross_margin']);
        $this->assertSame(7000, $r['expenses']);
        $this->assertSame(6600, $r['breakage']);
        $this->assertSame(400, $r['net_profit']);
        $this->assertEquals(10, $r['crates_sold']);
        $this->assertEquals(['Casier 12 SABC' => 10], $r['crates_by_group']);
        $this->assertSame('Bar La Joie', $r['customers'][0]['name']);
        $this->assertSame('33 Export', $r['products'][0]['name']);
    }

    public function test_bilan_page_opens_for_the_owner(): void
    {
        $this->get("/app/{$this->tenant->slug}/bilan")->assertOk()->assertSee('Bénéfice net')->assertSee('400 FCFA');
    }

    public function test_claude_reads_the_monthly_report_through_the_api(): void
    {
        [, $token] = ApiToken::issue($this->ownerOf($this->tenant), 'Claude');
        app(CurrentTenant::class)->set(null);

        $this->withHeaders(['Authorization' => "Bearer $token", 'Accept' => 'application/json'])
            ->getJson('/api/v1/bilan?mois='.now()->format('Y-m'))
            ->assertOk()->assertJsonPath('net_profit', 400);
    }
}
