<?php

namespace App\Services;

use App\Exceptions\ExpenseException;
use App\Models\Depot;
use App\Models\Expense;
use App\Models\PaymentAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Dépenses : l'argent sort d'un compte (espèces, MoMo, OM…) et passe dans la caisse ouverte
 * s'il y en a une. Une dépense ne se modifie pas : on l'annule (l'argent revient) et on la ressaisit.
 */
class ExpenseService
{
    public function __construct(
        private AccountLedger $ledger,
        private CashSessionService $cash,
        private SequenceService $sequences,
    ) {}

    /**
     * @param  array{depot_id: int, category: string, amount: int, payment_account_id: int, beneficiary?: ?string, description?: ?string, occurred_at?: mixed}  $data
     */
    public function create(array $data): Expense
    {
        $category = (string) ($data['category'] ?? '');
        $amount = (int) ($data['amount'] ?? 0);
        $description = trim((string) ($data['description'] ?? ''));

        if (! array_key_exists($category, Expense::CATEGORIES)) {
            throw new ExpenseException('Catégorie de dépense inconnue.');
        }
        if ($amount <= 0) {
            throw new ExpenseException('Le montant d\'une dépense doit être positif.');
        }
        if ($description === '' && in_array($category, Expense::NEEDS_DESCRIPTION, true)) {
            throw new ExpenseException('Décrivez la dépense (« '.Expense::CATEGORIES[$category].' »).');
        }

        $depot = Depot::findOrFail($data['depot_id']);
        $account = PaymentAccount::findOrFail($data['payment_account_id']);
        if (! $account->is_active) {
            throw new ExpenseException("Le compte « {$account->name} » est désactivé.");
        }

        return DB::transaction(function () use ($data, $depot, $account, $category, $amount, $description) {
            $session = $this->cash->forPayment($depot);
            $available = $session ? ($this->cash->expected($session)[$account->id] ?? 0) : $this->ledger->balance($account);
            if ($amount > $available) {
                throw new ExpenseException(sprintf('Fonds insuffisants : seulement %s FCFA disponibles sur « %s ».', number_format($available, 0, ',', ' '), $account->name));
            }

            $expense = Expense::create([
                'number' => $this->sequences->next('expense'),
                'depot_id' => $depot->id,
                'category' => $category,
                'amount' => $amount,
                'payment_account_id' => $account->id,
                'beneficiary' => trim((string) ($data['beneficiary'] ?? '')) ?: null,
                'description' => $description ?: null,
                'user_id' => auth()->id(),
                'occurred_at' => ! empty($data['occurred_at']) ? Carbon::parse($data['occurred_at']) : now(),
            ]);

            $label = Expense::CATEGORIES[$category].($description ? " — $description" : '');
            $this->ledger->post($account, -$amount, 'expense', $expense, "Dépense {$expense->number} : $label", $expense->occurred_at, $session);

            return $expense;
        });
    }

    public function cancel(Expense $expense, string $reason): Expense
    {
        if (trim($reason) === '') {
            throw new ExpenseException('Le motif d\'annulation est obligatoire.');
        }

        return DB::transaction(function () use ($expense, $reason) {
            $expense = Expense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if (! $expense->isValid()) {
                throw new ExpenseException('Cette dépense est déjà annulée.');
            }
            $expense->forceFill(['status' => Expense::CANCELLED, 'cancelled_by' => auth()->id(), 'cancelled_at' => now(), 'cancel_reason' => $reason])->save();

            $session = $this->cash->forPayment($expense->depot);
            $this->ledger->post($expense->account, $expense->amount, 'expense_cancel', $expense, "Annulation {$expense->number} : $reason", now(), $session);

            return $expense;
        });
    }
}
