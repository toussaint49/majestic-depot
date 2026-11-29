<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Support\CurrentTenant;
use App\Support\Roles;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/** Utilisateurs de l'entreprise active : compte, rôle et accès. */
class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Paramètres';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'utilisateur';

    protected static ?string $pluralModelLabel = 'utilisateurs';

    public static function getEloquentQuery(): Builder
    {
        $tenantId = app(CurrentTenant::class)->id();

        return parent::getEloquentQuery()
            ->whereIn('users.id', DB::table('tenant_user')->where('tenant_id', $tenantId)->select('user_id'));
    }

    /** Rôles qu'un utilisateur peut attribuer (seul un propriétaire nomme un propriétaire). */
    public static function roleOptions(): array
    {
        $options = Roles::LABELS;
        if (! auth()->user()?->hasRole(Roles::PROPRIETAIRE) && ! auth()->user()?->isSuperAdmin()) {
            unset($options[Roles::PROPRIETAIRE]);
        }

        return $options;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make()->columns(2)->schema([
                TextInput::make('name')->label('Nom')->required()->maxLength(255),
                TextInput::make('email')->label('E-mail (identifiant de connexion)')->email()->required()->maxLength(255)
                    ->unique(ignoreRecord: true),
                Select::make('role')->label('Rôle')->required()->options(fn () => self::roleOptions())
                    ->helperText('Gérant : saisie des ventes et dépenses sur téléphone (espace /gerant), sans accès à l\'administration.'),
                TextInput::make('password')->label('Mot de passe')->password()->revealable()
                    ->required(fn (string $operation) => $operation === 'create')->minLength(8)
                    ->dehydrated(fn ($state) => filled($state))
                    ->helperText(fn (string $operation) => $operation === 'edit' ? 'Laissez vide pour ne pas le changer.' : 'Au moins 8 caractères. Communiquez-le à la personne.'),
                Toggle::make('member_active')->label('Accès autorisé')->default(true)
                    ->helperText('Désactivez pour bloquer l\'accès sans supprimer l\'historique.'),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Nom')->searchable(),
                TextColumn::make('email')->label('E-mail')->searchable(),
                TextColumn::make('role')->label('Rôle')->badge()
                    ->state(fn (User $record) => collect($record->getRoleNames())->map(fn ($r) => Roles::LABELS[$r] ?? $r)->implode(', ')),
                IconColumn::make('member_active')->label('Accès')->boolean()
                    ->state(fn (User $record) => (bool) DB::table('tenant_user')->where('tenant_id', app(CurrentTenant::class)->id())->where('user_id', $record->id)->value('is_active')),
            ])
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
