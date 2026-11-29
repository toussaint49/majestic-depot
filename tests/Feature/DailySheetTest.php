<?php

namespace Tests\Feature;

use App\Http\Controllers\DailySheetController;
use App\Models\Depot;
use App\Models\Product;
use App\Models\User;
use App\Services\StockService;
use App\Support\CurrentTenant;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailySheetTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_sheet_pdf_is_generated_with_morning_stock(): void
    {
        $tenant = $this->makeTenant('Dépôt A');
        app(CurrentTenant::class)->set($tenant);
        $beer = Product::create(['name' => '33 Export', 'reference' => 'EXP65C']);
        $beer->units()->create(['name' => 'Bouteille', 'factor' => 1, 'price' => 0, 'is_active' => false]);
        $beer->units()->create(['name' => 'Casier', 'factor' => 12, 'price' => 8000]);
        $beer->units()->create(['name' => 'Demi-casier', 'factor' => 6, 'price' => 4000]);
        app(StockService::class)->receive(Depot::first(), $beer, 246, 588, occurredAt: now()->subDay());

        $this->actingAs($this->ownerOf($tenant))
            ->get(route('sales.daily-sheet', ['tenant' => $tenant->slug]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_crates_are_shown_with_halves_and_loose_bottles(): void
    {
        $this->assertSame('20', DailySheetController::crates(240, 12));
        $this->assertSame('20,5', DailySheetController::crates(246, 12));
        $this->assertSame('20 + 4 btl', DailySheetController::crates(244, 12));
    }

    public function test_user_without_sales_access_cannot_print_it(): void
    {
        $tenant = $this->makeTenant('Dépôt A');
        app(CurrentTenant::class)->set($tenant);
        $user = User::factory()->create();
        $tenant->users()->attach($user, ['is_active' => true]);
        $user->assignRole(Roles::MAGASINIER);

        $this->actingAs($user)->get(route('sales.daily-sheet', ['tenant' => $tenant->slug]))->assertForbidden();
    }
}
