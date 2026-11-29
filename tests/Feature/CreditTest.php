<?php

namespace Tests\Feature;

use App\Filament\Gerant\Pages\EncaisserCredit;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\PaymentAccounts\Pages\ManagePaymentAccounts;
use App\Models\ApiToken;
use App\Models\Customer;
use App\Models\Depot;
use App\Models\PaymentAccount;
use App\Models\Sale;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountLedger;
use App\Services\MonthlyReport;
use App\Services\SaleService;
use App\Services\TenantProvisioner;
use App\Support\CurrentTenant;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CreditTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Customer $customer;

    private PaymentAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        $this->tenant->update(['require_cash_session' => false]);
        app(CurrentTenant::class)->set($this->tenant);
        $this->customer = Customer::create(['name' => 'Bar La Joie']);
        $this->cash = PaymentAccount::where('kind', 'cash')->firstOrFail();
    }

    private function enter(User $user, string $panel = 'app'): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel($panel));
        Filament::setTenant($this->tenant);
        app(CurrentTenant::class)->set($this->tenant);
    }

    public function test_opening_debt_is_owed_but_not_counted_as_revenue(): void
    {
        $this->actingAs($this->ownerOf($this->tenant));
        $debt = app(SaleService::class)->recordOpeningDebt($this->customer, 200000, Depot::first());

        $this->assertStringStartsWith('CRD-', $debt->number);
        $this->assertTrue($debt->is_opening);
        $this->assertSame(200000, $this->customer->balance());
        $this->assertSame(0, app(MonthlyReport::class)->compute(now()->startOfMonth(), now()->endOfMonth())['revenue']);
        $this->assertSame(0, app(AccountLedger::class)->balance($this->cash));
    }

    public function test_gerant_records_a_credit_repayment(): void
    {
        $this->actingAs($this->ownerOf($this->tenant));
        app(SaleService::class)->recordOpeningDebt($this->customer, 50000, Depot::first());
        $gerant = User::factory()->create();
        app(TenantProvisioner::class)->addMember($this->tenant, $gerant, Roles::GERANT);
        $this->enter($gerant, 'gerant');

        Livewire::test(EncaisserCredit::class)
            ->fillForm(['customer_id' => $this->customer->id, 'amount' => 30000, 'payment_account_id' => $this->cash->id])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame(20000, $this->customer->balance());
        $this->assertSame(30000, app(AccountLedger::class)->balance($this->cash));

        Livewire::test(EncaisserCredit::class)
            ->fillForm(['customer_id' => $this->customer->id, 'amount' => 25000, 'payment_account_id' => $this->cash->id])
            ->call('save')->assertNotified('Remboursement refusé');
        $this->assertSame(20000, $this->customer->balance());
    }

    public function test_owner_records_opening_debt_and_opening_cash_in_the_panel(): void
    {
        $this->enter($this->ownerOf($this->tenant));
        Livewire::test(ViewCustomer::class, ['record' => $this->customer->getRouteKey()])
            ->callAction('openingDebt', ['amount' => 15000, 'date' => today()->toDateString()]);
        $this->assertSame(15000, $this->customer->balance());

        Livewire::test(ManagePaymentAccounts::class)
            ->callTableAction('opening', $this->cash, ['amount' => 1000000]);
        $this->assertSame(1000000, app(AccountLedger::class)->balance($this->cash));
        Livewire::test(ManagePaymentAccounts::class)->assertTableActionHidden('opening', $this->cash);
    }

    public function test_claude_enters_opening_debts_balances_and_repayments_through_the_api(): void
    {
        [, $token] = ApiToken::issue($this->ownerOf($this->tenant), 'Claude');
        app(CurrentTenant::class)->set(null);
        $api = fn (string $key) => $this->withHeaders(['Authorization' => "Bearer $token", 'Accept' => 'application/json', 'Idempotency-Key' => $key]);

        $api('c1')->postJson('/api/v1/credits-depart', ['customer_id' => $this->customer->id, 'amount' => 80000])->assertCreated();
        $api('s1')->postJson('/api/v1/soldes-depart', ['payment_account_id' => $this->cash->id, 'amount' => 500000])->assertCreated();
        $api('s2')->postJson('/api/v1/soldes-depart', ['payment_account_id' => $this->cash->id, 'amount' => 1])->assertStatus(422);
        $api('e1')->postJson('/api/v1/encaissements', ['customer_id' => $this->customer->id, 'amount' => 30000])->assertCreated();

        app(CurrentTenant::class)->set($this->tenant);
        $this->assertSame(50000, $this->customer->balance());
        $this->assertSame(530000, app(AccountLedger::class)->balance($this->cash));
        $this->assertSame(1, Sale::where('is_opening', true)->count());
    }
}
