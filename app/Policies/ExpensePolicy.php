<?php

namespace App\Policies;

use App\Models\Expense;
use App\Models\User;

class ExpensePolicy extends PermissionPolicy
{
    protected function module(): string
    {
        return 'depenses';
    }

    public function cancel(User $user, Expense $expense): bool
    {
        return $expense->isValid() && $user->can('depenses.cancel');
    }
}
