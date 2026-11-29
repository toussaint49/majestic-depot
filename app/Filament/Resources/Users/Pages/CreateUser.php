<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\TenantProvisioner;
use App\Support\CurrentTenant;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        if (! array_key_exists($data['role'], UserResource::roleOptions())) {
            throw ValidationException::withMessages(['data.role' => 'Rôle non autorisé.']);
        }
        $tenant = app(CurrentTenant::class)->get();

        return DB::transaction(function () use ($data, $tenant) {
            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            app(TenantProvisioner::class)->addMember($tenant, $user, $data['role']);
            $tenant->users()->updateExistingPivot($user->id, ['is_active' => (bool) ($data['member_active'] ?? true)]);

            return $user;
        });
    }
}
