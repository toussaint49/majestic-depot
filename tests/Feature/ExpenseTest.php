<?php

namespace Tests\Feature;

use App\Exceptions\ExpenseException;
use App\Filament\Resources\Expenses\Pages\CreateExpense;
use App\Filament\Resources\Expenses\Pages\ViewExpense;
use App\Models\ApiToken;
use App\Models\Depot;
use App\Models\Expense;
use App\Models\PaymentAccount;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountLedger;
use App\Services\CashSessionService;
use App\Services\ExpenseService;
use App\Services\TenantProvisioner;
use App\Support\CurrentTenant;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ExpenseTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private PaymentAccount $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        app(CurrentTenant::class)->set($this->tenant);
        $this->cash = PaymentAccount::where('kind', 'cash')->firstOrFail();
        app(AccountLedger::class)->post($this->cash, 100000, 'opening', null, 'Fonds de départ', now());
        $this->tenant->update(['require_cash_session' => false]);
    }

    private function enter(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);
        app(CurrentTenant::class)->set($this->tenant);
    }

    private function data(array $extra = []): array
    {
        return $extra + ['depot_id' => Depot::first()->id, 'category' => 'carburant', 'amount' => 5000, 'payment_account_id' => $this->cash->id];
    }

    public function test_expense_takes_money_out_and_cancel_puts_it_back(): void
    {
        $ledger = app(AccountLedger::class);
        $expense = app(ExpenseService::class)->create($this->data(['amount' => 70000, 'category' => 'salaires', 'beneficiary' => 'Gérant + chargeur']));

        $this->assertStringStartsWith('DEP-', $expense->number);
        $this->assertSame(30000, $ledger->balance($this->cash));

        app(ExpenseService::class)->cancel($expense, 'Erreur de montant');
        $this->assertSame(100000, $ledger->balance($this->cash));
        $this->assertSame(Expense::CANCELLED, $expense->fresh()->status);
    }

    public function test_expense_paid_in_cash_lowers_the_expected_cash_of_the_open_session(): void
    {
        $this->actingAs($this->ownerOf($this->tenant));
        $cash = app(CashSessionService::class);
        $session = $cash->open(Depot::first(), 100000);
        app(ExpenseService::class)->create($this->data(['amount' => 3000, 'category' => 'communication']));

        $this->assertSame(97000, $cash->expected($session)[$this->cash->id]);
    }

    public function test_expense_is_refused_without_funds_or_description(): void
    {
        $service = app(ExpenseService::class);
        try {
            $service->create($this->data(['amount' => 150000]));
            $this->fail('Fonds insuffisants attendus');
        } catch (ExpenseException $e) {
            $this->assertStringContainsString('Fonds insuffisants', $e->getMessage());
        }

        $this->expectException(ExpenseException::class);
        $service->create($this->data(['category' => 'imprevus']));
    }

    public function test_expense_is_entered_and_cancelled_in_the_panel(): void
    {
        $this->enter($this->ownerOf($this->tenant));
        Livewire::test(CreateExpense::class)
            ->fillForm($this->data(['category' => 'reparations', 'description' => 'Pneu du tricycle', 'amount' => 8000]))
            ->call('create')->assertHasNoFormErrors();

        $expense = Expense::firstOrFail();
        $this->assertSame(8000, $expense->amount);
        $slug = $this->tenant->slug;
        $this->get("/app/$slug/expenses")->assertOk()->assertSee('Pneu du tricycle');
        $this->get("/app/$slug/expenses/{$expense->id}")->assertOk();

        Livewire::test(ViewExpense::class, ['record' => $expense->getRouteKey()])
            ->callAction('cancel', ['reason' => 'Doublon']);
        $this->assertSame(Expense::CANCELLED, $expense->fresh()->status);
    }

    public function test_storekeeper_cannot_record_expenses(): void
    {
        $user = User::factory()->create();
        app(TenantProvisioner::class)->addMember($this->tenant, $user, Roles::MAGASINIER);
        $this->enter($user);

        $this->get("/app/{$this->tenant->slug}/expenses/create")->assertForbidden();
    }

    public function test_claude_records_an_expense_through_the_api(): void
    {
        [, $token] = ApiToken::issue($this->ownerOf($this->tenant), 'Claude');
        app(CurrentTenant::class)->set(null);
        $api = $this->withHeaders(['Authorization' => "Bearer $token", 'Accept' => 'application/json']);

        $api->withHeader('Idempotency-Key', 'dep-1')->postJson('/api/v1/depenses', ['category' => 'communication', 'amount' => 2000])
            ->assertCreated()->assertJsonPath('amount', 2000);
        $api->withHeader('Idempotency-Key', 'dep-2')->postJson('/api/v1/depenses', ['category' => 'autre', 'amount' => 999999])
            ->assertStatus(422);
        $api->getJson('/api/v1/journee?date='.now()->toDateString())->assertOk()->assertJsonPath('expenses.0.amount', 2000);
    }
}
