<?php

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Authentification de l'administration (/app) : un gérant (saisie seule) est envoyé
 * vers son espace /gerant au lieu de recevoir une erreur 403.
 */
class RedirectFieldUsers extends Authenticate
{
    protected function authenticate($request, array $guards): void
    {
        $user = Filament::auth()->user();
        if ($user && method_exists($user, 'isFieldOnly') && $user->is_active && $user->isFieldOnly()) {
            throw new HttpResponseException(redirect('/gerant'));
        }

        parent::authenticate($request, $guards);
    }
}
