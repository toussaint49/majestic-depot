<?php

namespace App\Policies;

class UserPolicy extends PermissionPolicy
{
    protected function module(): string
    {
        return 'utilisateurs';
    }
}
