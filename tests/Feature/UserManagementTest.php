<?php

namespace Tests\Feature;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantProvisioner;
use App\Support\CurrentTenant;
use App\Support\Roles;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->makeTenant('Dépôt A');
        $this->owner = $this->ownerOf($this->tenant);
        $this->enter($this->owner);
    }

    private function enter(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('app'));
        Filament::setTenant($this->tenant);
        app(CurrentTenant::class)->set($this->tenant);
    }

    public function test_owner_creates_a_gerant_who_lands_in_his_space(): void
    {
        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'Paul', 'email' => 'paul@depot.cm', 'password' => 'secret123', 'role' => Roles::GERANT, 'member_active' => true])
            ->call('create')->assertHasNoFormErrors();

        $paul = User::where('email', 'paul@depot.cm')->firstOrFail();
        $this->assertTrue(Hash::check('secret123', $paul->password));
        $this->assertTrue($paul->belongsToTenant($this->tenant));
        $this->assertTrue($paul->hasRole(Roles::GERANT));
        $this->assertTrue($paul->isFieldOnly());
        $this->get("/app/{$this->tenant->slug}/users")->assertOk()->assertSee('paul@depot.cm');
    }

    public function test_role_and_access_are_changed_and_password_kept_when_empty(): void
    {
        $user = User::factory()->create(['password' => 'ancien123']);
        app(TenantProvisioner::class)->addMember($this->tenant, $user, Roles::GERANT);

        Livewire::test(EditUser::class, ['record' => $user->getRouteKey()])
            ->assertFormSet(['role' => Roles::GERANT, 'member_active' => true])
            ->fillForm(['role' => Roles::CAISSIER, 'member_active' => false, 'password' => ''])
            ->call('save')->assertHasNoFormErrors();

        $user->refresh();
        $this->assertTrue($user->hasRole(Roles::CAISSIER));
        $this->assertFalse($user->hasRole(Roles::GERANT));
        $this->assertFalse($user->belongsToTenant($this->tenant));
        $this->assertTrue(Hash::check('ancien123', $user->password));
    }

    public function test_owner_cannot_demote_or_block_himself(): void
    {
        Livewire::test(EditUser::class, ['record' => $this->owner->getRouteKey()])
            ->fillForm(['role' => Roles::GERANT])
            ->call('save')->assertHasErrors(['data.role']);
        $this->assertTrue($this->owner->fresh()->hasRole(Roles::PROPRIETAIRE));
    }

    public function test_users_of_another_company_are_not_listed(): void
    {
        $other = $this->makeTenant('Dépôt B');
        $stranger = $this->ownerOf($other);
        $this->enter($this->owner);

        $this->get("/app/{$this->tenant->slug}/users")->assertOk()->assertDontSee($stranger->email);
        $this->get("/app/{$this->tenant->slug}/users/{$stranger->id}/edit")->assertNotFound();
    }

    public function test_administrator_cannot_create_an_owner(): void
    {
        $admin = User::factory()->create();
        app(TenantProvisioner::class)->addMember($this->tenant, $admin, Roles::ADMINISTRATEUR);
        $this->enter($admin);

        Livewire::test(CreateUser::class)
            ->fillForm(['name' => 'X', 'email' => 'x@depot.cm', 'password' => 'secret123', 'role' => Roles::PROPRIETAIRE])
            ->call('create')->assertHasErrors();
        $this->assertNull(User::where('email', 'x@depot.cm')->first());
    }
}
