<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Support\CurrentTenant;
use App\Support\Roles;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['role'] = $this->getRecord()->getRoleNames()->first();
        $data['member_active'] = (bool) DB::table('tenant_user')->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('user_id', $this->getRecord()->id)->value('is_active');

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $self = $record->is(auth()->user());
        $currentRole = $record->getRoleNames()->first();
        if ($data['role'] !== $currentRole && ! array_key_exists($data['role'], UserResource::roleOptions())) {
            throw ValidationException::withMessages(['data.role' => 'Rôle non autorisé.']);
        }
        if ($currentRole === Roles::PROPRIETAIRE && ! array_key_exists(Roles::PROPRIETAIRE, UserResource::roleOptions())) {
            throw ValidationException::withMessages(['data.role' => 'Seul un propriétaire peut modifier un propriétaire.']);
        }
        if ($self && ($data['role'] !== $currentRole || ! $data['member_active'])) {
            throw ValidationException::withMessages(['data.role' => 'Vous ne pouvez pas changer votre propre rôle ni bloquer votre propre accès.']);
        }

        DB::transaction(function () use ($record, $data) {
            $record->fill(collect($data)->only(['name', 'email', 'password'])->all())->save();
            $record->syncRoles([$data['role']]);
            app(CurrentTenant::class)->get()->users()->updateExistingPivot($record->id, ['is_active' => (bool) $data['member_active']]);
        });

        return $record;
    }
}
