<?php

namespace Tests\Feature;

use App\Filament\Gerant\Pages\Journee;
use App\Filament\Gerant\Pages\NouvelleDepense;
use App\Filament\Gerant\Pages\NouvelleVente;
use App\Models\Customer;
use App\Models\Depot;
use App\Models\Expense;
use App\Models\PackagingType;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountLedger;
use App\Services\CashSessionService;
use App\Services\PackagingService;
use App\Services\StockService;
use App\Services\TenantProvisioner;
use App\Support\CurrentTenant;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GerantSpaceTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $gerant;

    private ProductUnit $crate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        $this->tenant->update(['require_cash_session' => false]);
        app(CurrentTenant::class)->set($this->tenant);

        $empty = PackagingType::create(['name' => 'Bouteille 65cl', 'code' => 'BV65']);
        $beer = Product::create(['name' => '33 Export', 'reference' => 'EXP65C']);
        $beer->units()->create(['name' => 'Bouteille', 'factor' => 1, 'price' => 0, 'is_active' => false]);
        $this->crate = $beer->units()->create(['name' => 'Casier', 'factor' => 12, 'price' => 8000]);
        $this->crate->packagings()->create(['packaging_type_id' => $empty->id, 'quantity' => 12]);
        app(StockService::class)->receive(Depot::first(), $beer, 120, 550);

        $this->gerant = User::factory()->create();
        app(TenantProvisioner::class)->addMember($this->tenant, $this->gerant, Roles::GERANT);
    }

    private function enterGerant(): void
    {
        $this->actingAs($this->gerant);
        Filament::setCurrentPanel(Filament::getPanel('gerant'));
        Filament::setTenant($this->tenant);
        app(CurrentTenant::class)->set($this->tenant);
    }

    public function test_gerant_is_sent_to_his_space_and_kept_out_of_the_admin(): void
    {
        $this->assertTrue($this->gerant->isFieldOnly());
        $this->assertFalse($this->ownerOf($this->tenant)->isFieldOnly());

        $this->actingAs($this->gerant)->get("/app/{$this->tenant->slug}")->assertRedirect('/gerant');
        $this->actingAs($this->gerant)->get("/gerant/{$this->tenant->slug}/journee")->assertOk()->assertSee('Ma journée');
        $this->actingAs($this->gerant)->get("/gerant/{$this->tenant->slug}/nouvelle-vente")->assertOk();
        $this->actingAs($this->gerant)->get("/gerant/{$this->tenant->slug}/nouvelle-depense")->assertOk();
    }

    public function test_gerant_has_no_access_to_purchases_stock_or_settings(): void
    {
        $this->enterGerant();
        foreach (['achats.view', 'stocks.view', 'rapports.view', 'parametres.update', 'inventaires.view', 'depenses.cancel', 'ventes.cancel'] as $permission) {
            $this->assertFalse($this->gerant->can($permission), $permission);
        }
        $this->assertTrue($this->gerant->can('ventes.create'));
    }

    public function test_gerant_records_a_sale_on_his_phone(): void
    {
        $customer = Customer::create(['name' => 'Bar La Joie']);
        $this->enterGerant();

        Livewire::test(NouvelleVente::class)
            ->fillForm([
                'customer_id' => $customer->id,
                'lines' => [['product_unit_id' => $this->crate->id, 'quantity' => 3]],
                'empties_returned' => true,
                'amount' => 20000,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Vente VTE-000001 enregistrée');

        $sale = Sale::firstOrFail();
        $this->assertSame(24000, $sale->total);
        $this->assertSame(4000, $sale->credit_amount);
        $this->assertSame($this->gerant->id, $sale->user_id);
        $this->assertSame(36, app(PackagingService::class)->available(Depot::first(), PackagingType::first()));
    }

    public function test_sale_without_empties_is_refused(): void
    {
        $this->enterGerant();
        Livewire::test(NouvelleVente::class)
            ->fillForm(['lines' => [['product_unit_id' => $this->crate->id, 'quantity' => 1]], 'empties_returned' => false])
            ->call('save')
            ->assertHasFormErrors(['empties_returned']);
        $this->assertSame(0, Sale::count());
    }

    public function test_full_payment_is_the_default(): void
    {
        $this->enterGerant();
        Livewire::test(NouvelleVente::class)
            ->fillForm(['lines' => [['product_unit_id' => $this->crate->id, 'quantity' => 1]], 'empties_returned' => true])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(0, Sale::firstOrFail()->credit_amount);
    }

    public function test_gerant_records_an_expense_and_sees_his_day(): void
    {
        $cash = PaymentAccount::where('kind', 'cash')->firstOrFail();
        app(AccountLedger::class)->post($cash, 50000, 'opening', null, 'Fonds', now());
        $this->enterGerant();

        Livewire::test(NouvelleDepense::class)
            ->fillForm(['category' => 'carburant', 'amount' => 3000, 'payment_account_id' => $cash->id])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(3000, Expense::firstOrFail()->amount);

        Livewire::test(Journee::class)->assertSee('Carburant (livraison tricycle)')->assertSee('3 000 FCFA');
    }

    public function test_gerant_opens_and_closes_the_cash_register(): void
    {
        $this->tenant->update(['require_cash_session' => true]);
        $this->enterGerant();
        $page = Livewire::test(Journee::class)->callAction('open', ['float' => 0]);
        $this->assertNotNull(app(CashSessionService::class)->current(Depot::first()));

        $counted = PaymentAccount::where('is_active', true)->pluck('id')->mapWithKeys(fn ($id) => [$id => 0])->all();
        Livewire::test(Journee::class)->callAction('close', ['counted' => $counted]);
        $this->assertNull(app(CashSessionService::class)->current(Depot::first()));
    }
}
