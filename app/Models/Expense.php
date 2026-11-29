<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    use Auditable, BelongsToTenant;

    public const VALID = 'valid';

    public const CANCELLED = 'cancelled';

    public const CATEGORIES = [
        'communication' => 'Crédit de communication',
        'carburant' => 'Carburant (livraison tricycle)',
        'salaires' => 'Salaires',
        'reparations' => 'Pannes et réparations',
        'internet' => 'Connexion internet',
        'loyer' => 'Loyer',
        'imprevus' => 'Imprévus',
        'autre' => 'Autre',
    ];

    /** Catégories pour lesquelles une description est obligatoire. */
    public const NEEDS_DESCRIPTION = ['reparations', 'imprevus', 'autre'];

    protected $attributes = ['status' => self::VALID];

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'occurred_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function isValid(): bool
    {
        return $this->status === self::VALID;
    }

    public function depot(): BelongsTo
    {
        return $this->belongsTo(Depot::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PaymentAccount::class, 'payment_account_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
