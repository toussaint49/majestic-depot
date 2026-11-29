<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashSession;
use App\Models\Customer;
use App\Models\Depot;
use App\Models\Expense;
use App\Models\PackagingLevel;
use App\Models\PackagingType;
use App\Models\Payment;
use App\Models\PaymentAccount;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\StockLevel;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Services\AccountLedger;
use App\Services\CashSessionService;
use App\Services\CatalogueImporter;
use App\Services\CatalogueImportFailed;
use App\Services\ExpenseService;
use App\Services\InventoryService;
use App\Services\MonthlyReport;
use App\Services\PackagingCapital;
use App\Services\PaymentService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * API utilisée par Claude pour enregistrer les factures fournisseurs et les fiches de
 * vente. Toutes les règles métier passent par les mêmes services que l'application.
 */
class V1Controller extends Controller
{
    private function allow(string $permission): void
    {
        abort_unless(auth()->user()->can($permission), 403, "Permission « $permission » manquante.");
    }

    /** Tout ce qu'il faut pour faire correspondre une facture ou une fiche au catalogue. */
    public function catalogue(): JsonResponse
    {
        $this->allow('produits.view');

        return response()->json([
            'depots' => Depot::where('is_active', true)->orderBy('id')->get(['id', 'name', 'code', 'unit_value']),
            'products' => Product::with(['units' => fn ($q) => $q->where('is_active', true)->orderBy('factor'), 'units.packagings'])
                ->where('is_active', true)->orderBy('name')->get()
                ->map(fn (Product $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'reference' => $p->reference,
                    'units' => $p->units->map(fn ($u) => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'factor' => $u->factor,
                        'price' => $u->price,
                        'empties' => $u->packagings->map(fn ($r) => ['packaging_type_id' => $r->packaging_type_id, 'quantity' => $r->quantity]),
                    ]),
                ]),
            'packaging_types' => PackagingType::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code', 'unit_value']),
            'payment_accounts' => PaymentAccount::where('is_active', true)->orderBy('id')->get(['id', 'name', 'kind']),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone']),
            'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name', 'phone']),
        ]);
    }

    /** Stock de boissons et de vides, en unité de base. */
    public function stock(Request $request): JsonResponse
    {
        $this->allow('stocks.view');
        $depotId = $request->integer('depot_id') ?: Depot::orderBy('id')->value('id');

        return response()->json([
            'depot_id' => $depotId,
            'products' => StockLevel::where('depot_id', $depotId)->with('product:id,name')->get()
                ->map(fn ($l) => ['product_id' => $l->product_id, 'name' => $l->product?->name, 'quantity' => $l->quantity, 'avg_cost' => (float) $l->avg_cost]),
            'packaging' => PackagingLevel::where('depot_id', $depotId)->with('packagingType:id,name')->get()
                ->map(fn ($l) => ['packaging_type_id' => $l->packaging_type_id, 'name' => $l->packagingType?->name, 'quantity' => $l->quantity]),
        ]);
    }

    /**
     * Bilan d'une journée pour les contrôles croisés de la fiche de vente :
     * stock au début et à la fin, entrées, ventes, encaissements par compte.
     */
    public function day(Request $request): JsonResponse
    {
        $this->allow('ventes.view');
        $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'depot_id' => ['nullable', 'integer']]);
        $depotId = $request->integer('depot_id') ?: Depot::orderBy('id')->value('id');
        $from = Carbon::parse($request->string('date'))->startOfDay();
        $to = $from->copy()->endOfDay();

        $movements = StockMovement::where('depot_id', $depotId)->whereBetween('occurred_at', [$from, $to])
            ->selectRaw('product_id, type, sum(quantity) as qty')->groupBy('product_id', 'type')->get();
        $before = StockMovement::where('depot_id', $depotId)->where('occurred_at', '<', $from)
            ->selectRaw('product_id, sum(quantity) as qty')->groupBy('product_id')->pluck('qty', 'product_id');

        $products = Product::whereIn('id', $movements->pluck('product_id')->merge($before->keys())->unique())->pluck('name', 'id');
        $perProduct = $products->map(function ($name, $id) use ($movements, $before) {
            $own = $movements->where('product_id', $id);
            $opening = (int) ($before[$id] ?? 0);
            $net = (int) $own->sum('qty');

            return [
                'product_id' => $id,
                'name' => $name,
                'opening' => $opening,
                'movements' => $own->mapWithKeys(fn ($m) => [$m->type->value => (int) $m->qty])->all(),
                'closing' => $opening + $net,
            ];
        })->values();

        $sales = Sale::regular()->where('depot_id', $depotId)->where('status', Sale::VALIDATED)->whereBetween('occurred_at', [$from, $to]);
        $payments = Payment::where('depot_id', $depotId)->where('status', Payment::VALID)->whereBetween('occurred_at', [$from, $to])
            ->selectRaw('payment_account_id, sum(amount) as total')->groupBy('payment_account_id')->pluck('total', 'payment_account_id');

        return response()->json([
            'date' => $from->toDateString(),
            'depot_id' => $depotId,
            'products' => $perProduct,
            'sales' => [
                'count' => (clone $sales)->count(),
                'total' => (int) (clone $sales)->sum('total'),
                'paid_at_sale' => (int) (clone $sales)->sum('paid_at_sale'),
                'credit' => (int) (clone $sales)->sum('credit_amount'),
                'numbers' => (clone $sales)->orderBy('id')->pluck('number'),
            ],
            'payments_by_account' => $payments->map(fn ($v) => (int) $v),
            'purchases' => Purchase::where('depot_id', $depotId)->where('status', Purchase::VALIDATED)->whereBetween('occurred_at', [$from, $to])
                ->get(['number', 'invoice_number', 'total']),
            'expenses' => Expense::where('depot_id', $depotId)->where('status', Expense::VALID)->whereBetween('occurred_at', [$from, $to])
                ->get(['number', 'category', 'amount', 'payment_account_id', 'description']),
        ]);
    }

    /** Import du catalogue (mêmes lignes que le fichier CSV). Tout ou rien. */
    public function importCatalogue(Request $request, CatalogueImporter $importer): JsonResponse
    {
        $this->allow('produits.create');
        $data = $request->validate(['rows' => ['required', 'array', 'min:1'], 'rows.*' => ['array']]);

        try {
            return response()->json($importer->import($data['rows']));
        } catch (CatalogueImportFailed $e) {
            return response()->json(['error' => 'Import annulé.', 'errors' => $e->report['errors']], 422);
        }
    }

    public function storeSupplier(Request $request): JsonResponse
    {
        $this->allow('fournisseurs.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:30'], 'address' => ['nullable', 'string', 'max:255']]);
        $existing = Supplier::where('name', $data['name'])->first();

        return response()->json($existing ?? Supplier::create($data), $existing ? 200 : 201);
    }

    public function storeCustomer(Request $request): JsonResponse
    {
        $this->allow('clients.create');
        $data = $request->validate(['name' => ['required', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:30'], 'address' => ['nullable', 'string', 'max:255']]);
        $existing = Customer::where('name', $data['name'])->first();

        return response()->json($existing ?? Customer::create($data), $existing ? 200 : 201);
    }

    public function storePurchase(Request $request, PurchaseService $purchases): JsonResponse
    {
        $this->allow('achats.create');
        $data = $request->validate([
            'depot_id' => ['nullable', 'integer'],
            'supplier_id' => ['required', 'integer'],
            'invoice_number' => ['nullable', 'string', 'max:60'],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_unit_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'lines.*.unit_price' => ['required', 'integer', 'min:0'],
            'empties_returned' => ['nullable', 'array'],
            'empties_returned.*.packaging_type_id' => ['required', 'integer'],
            'empties_returned.*.quantity' => ['required', 'integer', 'min:1'],
            'payments' => ['nullable', 'array'],
            'payments.*.payment_account_id' => ['required', 'integer'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
        ]);
        $data['depot_id'] ??= Depot::orderBy('id')->value('id');
        $data['notes'] = trim(($data['notes'] ?? '').' [saisi par Claude]');

        $purchase = $purchases->create($data);

        return response()->json($purchase->load('lines'), 201);
    }

    public function storeSale(Request $request, SaleService $sales): JsonResponse
    {
        $this->allow('ventes.create');
        $data = $request->validate([
            'depot_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'occurred_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'empties_returned' => ['required', 'boolean'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.product_unit_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'lines.*.surcharge' => ['nullable', 'integer', 'min:0'],
            'lines.*.surcharge_reason' => ['nullable', 'string', 'max:255'],
            'payments' => ['nullable', 'array'],
            'payments.*.payment_account_id' => ['required', 'integer'],
            'payments.*.amount' => ['required', 'integer', 'min:1'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
        ]);
        $data['depot_id'] ??= Depot::orderBy('id')->value('id');
        $data['notes'] = trim(($data['notes'] ?? '').' [saisi par Claude]');

        return response()->json($sales->create($data)->load('lines'), 201);
    }

    /** Crédits de départ : dettes clients antérieures à l'application (hors chiffre d'affaires). */
    public function storeOpeningDebt(Request $request, SaleService $sales): JsonResponse
    {
        $this->allow('ventes.create');
        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'amount' => ['required', 'integer', 'min:1'],
            'date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            'depot_id' => ['nullable', 'integer'],
        ]);
        $depot = Depot::findOrFail($data['depot_id'] ?? Depot::orderBy('id')->value('id'));

        return response()->json($sales->recordOpeningDebt(Customer::findOrFail($data['customer_id']), $data['amount'], $depot, $data['date'] ?? null, trim(($data['notes'] ?? '').' [saisi par Claude]')), 201);
    }

    /** Solde de départ d'un compte (espèces, MoMo, OM), une seule fois par compte. */
    public function storeOpeningBalance(Request $request, AccountLedger $ledger): JsonResponse
    {
        $this->allow('parametres.update');
        $data = $request->validate(['payment_account_id' => ['required', 'integer'], 'amount' => ['required', 'integer', 'min:0'], 'date' => ['nullable', 'date']]);

        return response()->json($ledger->setOpening(PaymentAccount::findOrFail($data['payment_account_id']), $data['amount'], isset($data['date']) ? Carbon::parse($data['date']) : null), 201);
    }

    /** Remboursement d'un crédit client (réparti sur ses ventes les plus anciennes). */
    public function storeCustomerPayment(Request $request, PaymentService $payments): JsonResponse
    {
        $this->allow('paiements.create');
        $data = $request->validate([
            'customer_id' => ['required', 'integer'],
            'amount' => ['required', 'integer', 'min:1'],
            'payment_account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:255'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        $account = PaymentAccount::findOrFail($data['payment_account_id'] ?? PaymentAccount::where('kind', 'cash')->where('is_active', true)->orderBy('id')->value('id'));

        return response()->json($payments->recordCustomerPayment(Customer::findOrFail($data['customer_id']), $account, $data['amount'], null, $data['reference'] ?? null, $data['occurred_at'] ?? null, Depot::orderBy('id')->first()), 201);
    }

    /** Bilan d'un mois : ventes, marge, dépenses, casse, bénéfice net, meilleurs produits et clients. */
    public function report(Request $request, MonthlyReport $report): JsonResponse
    {
        $this->allow('rapports.view');
        $request->validate(['mois' => ['nullable', 'date_format:Y-m'], 'depot_id' => ['nullable', 'integer']]);
        $from = Carbon::parse(($request->input('mois') ?: now()->format('Y-m')).'-01')->startOfMonth();

        return response()->json($report->compute($from, $from->copy()->endOfMonth(), Depot::find($request->integer('depot_id'))));
    }

    /** Capital : emballages (vides + pleins) × valeur d'un casier, et stock de boissons au coût moyen. */
    public function capital(Request $request, PackagingCapital $capital): JsonResponse
    {
        $this->allow('inventaires.view');
        $depot = Depot::find($request->integer('depot_id')) ?? Depot::orderBy('id')->firstOrFail();
        $crates = $capital->crates($depot)->map(fn ($c) => [
            'packaging_type_id' => $c['type']->id, 'code' => $c['type']->code, 'name' => $c['type']->name,
            'empty' => $c['empty'], 'full' => $c['full'], 'total' => $c['total'], 'unit_value' => $c['unit_value'], 'value' => $c['value'],
        ]);

        return response()->json([
            'depot_id' => $depot->id,
            'crates' => $crates,
            'packaging_value' => $crates->sum('value'),
            'stock_value' => round($capital->stockValue($depot)),
            'formats' => $capital->formats()->map(fn ($f) => [
                'crate_type_id' => $f['crate']->id, 'bottle_type_id' => $f['bottle']?->id, 'bottles_per_crate' => $f['per_crate'], 'label' => $f['label'],
            ]),
        ]);
    }

    /**
     * Inventaire (mensuel ou de départ) depuis la photo d'une fiche d'inventaire.
     * produits : casiers pleins + bouteilles en plus (+ prix d'achat d'un casier pour un produit sans stock).
     * vides : casiers vides par format (casier + bouteille). « validate » applique les écarts.
     */
    public function storeInventory(Request $request, InventoryService $inventories, PackagingCapital $capital): JsonResponse
    {
        $this->allow('inventaires.create');
        $data = $request->validate([
            'depot_id' => ['nullable', 'integer'],
            'counted_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'validate' => ['boolean'],
            'products' => ['nullable', 'array'],
            'products.*.product_id' => ['required', 'integer'],
            'products.*.crates' => ['required', 'integer', 'min:0'],
            'products.*.bottles' => ['nullable', 'integer', 'min:0'],
            'products.*.crate_cost' => ['nullable', 'integer', 'min:0'],
            'empties' => ['nullable', 'array'],
            'empties.*.crate_type_id' => ['required', 'integer'],
            'empties.*.bottle_type_id' => ['nullable', 'integer'],
            'empties.*.empty_crates' => ['required', 'integer', 'min:0'],
            'empties.*.missing_bottles' => ['nullable', 'integer', 'min:0'],
        ]);
        if (empty($data['products']) && empty($data['empties'])) {
            return response()->json(['error' => 'Rien à compter : products ou empties requis.'], 422);
        }
        if ($data['validate'] ?? false) {
            $this->allow('inventaires.validate');
        }

        $formats = $capital->formats()->keyBy('key');
        $empties = [];
        foreach ($data['empties'] ?? [] as $e) {
            $format = $formats[$e['crate_type_id'].'-'.($e['bottle_type_id'] ?? 0)] ?? null;
            if (! $format) {
                return response()->json(['error' => "Format d'emballage inconnu (casier {$e['crate_type_id']}, bouteille ".($e['bottle_type_id'] ?? '—').'). Voir GET /v1/capital › formats.'], 422);
            }
            $empties[] = $e + ['bottles_per_crate' => $format['per_crate']];
        }

        $counts = [];
        $costs = [];
        foreach ($data['products'] ?? [] as $p) {
            $product = Product::with('units')->findOrFail($p['product_id']);
            $factor = max(1, (int) $product->units->where('is_active', true)->max('factor'));
            $counts[$product->id] = $p['crates'] * $factor + (int) ($p['bottles'] ?? 0);
            $costs[$product->id] = isset($p['crate_cost']) ? $p['crate_cost'] / $factor : null;
        }

        try {
            $inventory = DB::transaction(function () use ($data, $inventories, $counts, $costs, $empties) {
                $depot = Depot::findOrFail($data['depot_id'] ?? Depot::orderBy('id')->value('id'));
                $inventory = $inventories->start($depot, isset($data['counted_at']) ? Carbon::parse($data['counted_at']) : null, trim(($data['notes'] ?? '').' [saisi par Claude]'));
                $inventories->setCounts($inventory, $counts, $costs);
                $inventories->setPackagingCounts($inventory, $empties);

                return ($data['validate'] ?? false) ? $inventories->validate($inventory) : $inventory;
            });
        } catch (\LogicException $e) {
            if (get_class($e) !== \LogicException::class) {
                throw $e; // InvalidArgumentException : rendue en 422 par bootstrap/app.php ; le reste est un bug
            }

            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($inventory->fresh()->load('lines', 'packagingLines'), 201);
    }

    /** Dépense (communication, carburant, salaires, pannes, internet, loyer, imprévus, autre). */
    public function storeExpense(Request $request, ExpenseService $expenses): JsonResponse
    {
        $this->allow('depenses.create');
        $data = $request->validate([
            'depot_id' => ['nullable', 'integer'],
            'category' => ['required', 'string', 'in:'.implode(',', array_keys(Expense::CATEGORIES))],
            'amount' => ['required', 'integer', 'min:1'],
            'payment_account_id' => ['nullable', 'integer'],
            'beneficiary' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'occurred_at' => ['nullable', 'date'],
        ]);
        $data['depot_id'] ??= Depot::orderBy('id')->value('id');
        $data['payment_account_id'] ??= PaymentAccount::where('kind', 'cash')->where('is_active', true)->orderBy('id')->value('id');
        $data['description'] = trim(($data['description'] ?? '').' [saisi par Claude]');

        return response()->json($expenses->create($data), 201);
    }

    public function cash(Request $request, CashSessionService $cash): JsonResponse
    {
        $this->allow('caisses.view');
        $depot = Depot::findOrFail($request->integer('depot_id') ?: Depot::orderBy('id')->value('id'));
        $session = $cash->current($depot) ?? CashSession::where('depot_id', $depot->id)->latest('id')->first();

        return response()->json([
            'session' => $session,
            'expected' => $session?->isOpen() ? $cash->expected($session) : null,
            'suggested_float' => $cash->suggestedFloat(),
        ]);
    }

    public function openCash(Request $request, CashSessionService $cash): JsonResponse
    {
        $this->allow('caisses.open');
        $data = $request->validate(['depot_id' => ['nullable', 'integer'], 'opening_float' => ['required', 'integer', 'min:0'], 'reason' => ['nullable', 'string', 'max:255']]);
        $depot = Depot::findOrFail($data['depot_id'] ?? Depot::orderBy('id')->value('id'));

        return response()->json($cash->open($depot, $data['opening_float'], $data['reason'] ?? null), 201);
    }

    /** Clôture avec les montants relevés sur la fiche. La validation reste faite par le propriétaire. */
    public function closeCash(Request $request, CashSessionService $cash): JsonResponse
    {
        $this->allow('caisses.close');
        $data = $request->validate([
            'depot_id' => ['nullable', 'integer'],
            'counted' => ['required', 'array'],
            'counted.*' => ['integer', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);
        $depot = Depot::findOrFail($data['depot_id'] ?? Depot::orderBy('id')->value('id'));
        $session = $cash->current($depot);
        abort_unless($session, 422, 'Aucune caisse ouverte.');

        return response()->json($cash->close($session, $data['counted'], $data['notes'] ?? null)->load('counts'));
    }
}
