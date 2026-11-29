<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\PackagingType;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Import du catalogue (emballages, produits et conditionnements, fournisseurs, clients)
 * à partir de lignes simples. Rejouable : chaque élément est retrouvé par son nom
 * (ou son code pour les emballages) et mis à jour au lieu d'être recréé.
 *
 * Colonnes : type ; nom ; code ; conditionnement ; facteur ; prix ; vides ; telephone
 * - emballage : nom, code
 * - produit   : nom, code (référence), conditionnement, facteur, prix, vides (« CODE:qté|CODE:qté »)
 *               une ligne par conditionnement ; le conditionnement de base (facteur 1) est créé
 *               automatiquement s'il manque, désactivé à la vente.
 * - fournisseur / client : nom, telephone
 */
class CatalogueImporter
{
    public const COLUMNS = ['type', 'nom', 'code', 'conditionnement', 'facteur', 'prix', 'vides', 'telephone'];

    /** @return array<string, list<array<string, string>>|string> */
    public static function parseCsv(string $contents): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents);
        $lines = preg_split('/\r\n|\n|\r/', trim($contents));
        $delimiter = substr_count($lines[0] ?? '', ';') >= substr_count($lines[0] ?? '', ',') ? ';' : ',';
        $header = array_map(fn ($h) => mb_strtolower(trim($h)), str_getcsv(array_shift($lines) ?? '', $delimiter));

        if (! in_array('type', $header, true) || ! in_array('nom', $header, true)) {
            throw new InvalidArgumentException('La première ligne doit contenir au moins les colonnes « type » et « nom ».');
        }

        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '' || str_starts_with(trim($line), '#')) {
                continue;
            }
            $values = str_getcsv($line, $delimiter);
            $rows[] = array_combine($header, array_pad(array_slice($values, 0, count($header)), count($header), ''));
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: array<string, int>, updated: array<string, int>, errors: list<string>}
     */
    public function import(array $rows): array
    {
        $report = ['created' => [], 'updated' => [], 'errors' => []];
        $count = function (string $kind, bool $created) use (&$report) {
            $bucket = $created ? 'created' : 'updated';
            $report[$bucket][$kind] = ($report[$bucket][$kind] ?? 0) + 1;
        };

        // Les emballages d'abord : les produits y font référence.
        usort($rows, fn ($a, $b) => (self::type($a) === 'emballage' ? 0 : 1) <=> (self::type($b) === 'emballage' ? 0 : 1));

        DB::transaction(function () use ($rows, $count, &$report) {
            foreach ($rows as $i => $row) {
                $line = $i + 2;
                $name = trim((string) ($row['nom'] ?? ''));
                if ($name === '') {
                    continue;
                }

                try {
                    match (self::type($row)) {
                        'emballage' => $this->packaging($row, $name, $count),
                        'produit' => $this->product($row, $name, $count),
                        'fournisseur' => $this->party(Supplier::class, 'fournisseur', $row, $name, $count),
                        'client' => $this->party(Customer::class, 'client', $row, $name, $count),
                        default => throw new InvalidArgumentException('type inconnu « '.($row['type'] ?? '').' »'),
                    };
                } catch (InvalidArgumentException $e) {
                    $report['errors'][] = "« $name » : ".$e->getMessage();
                }
            }

            if ($report['errors'] !== []) {
                // Tout ou rien : on n'enregistre pas un catalogue à moitié importé.
                throw new CatalogueImportFailed($report);
            }
        });

        return $report;
    }

    private static function type(array $row): string
    {
        return mb_strtolower(trim((string) ($row['type'] ?? '')));
    }

    private function packaging(array $row, string $name, callable $count): void
    {
        $code = strtoupper(trim((string) ($row['code'] ?? '')));
        if ($code === '') {
            throw new InvalidArgumentException('code d\'emballage obligatoire');
        }
        $type = PackagingType::where('code', $code)->first();
        $created = ! $type;
        $type ??= new PackagingType(['code' => $code]);
        $type->fill(['name' => $name, 'is_active' => true])->save();
        $count('emballages', $created);
    }

    private function product(array $row, string $name, callable $count): void
    {
        $unitName = trim((string) ($row['conditionnement'] ?? '')) ?: 'Bouteille';
        $factor = (int) ($row['facteur'] ?? 1);
        $price = (int) preg_replace('/\D/', '', (string) ($row['prix'] ?? '0'));
        if ($factor < 1) {
            throw new InvalidArgumentException('le facteur doit être un entier positif');
        }

        $product = Product::where('name', $name)->first();
        if (! $product) {
            $product = Product::create(['name' => $name, 'reference' => $this->reference(trim((string) ($row['code'] ?? '')), $name)]);
            $count('produits', true);
        }

        if ($factor !== 1 && ! $product->units()->where('factor', 1)->exists()) {
            $product->units()->create(['name' => $product->base_unit_name ?: 'Bouteille', 'factor' => 1, 'price' => intdiv($price, $factor), 'is_active' => false]);
        }

        $unit = $product->units()->where('name', $unitName)->first();
        if ($unit && $unit->factor !== $factor) {
            throw new InvalidArgumentException("le conditionnement « $unitName » existe déjà avec un facteur {$unit->factor}");
        }
        if (! $unit && $factor === 1 && ($base = $product->units()->where('factor', 1)->first())) {
            $unit = $base; // un seul conditionnement de base par produit
        }
        $created = ! $unit;
        $unit ??= $product->units()->make(['factor' => $factor]);
        $unit->fill(['name' => $unitName, 'price' => $price, 'is_active' => true])->save(); // prix 0 : achetable, mais la vente est refusée tant que le prix manque
        $count('conditionnements', $created);

        $unit->packagings()->delete();
        foreach (array_filter(array_map('trim', explode('|', (string) ($row['vides'] ?? '')))) as $rule) {
            [$code, $qty] = array_pad(array_map('trim', explode(':', $rule)), 2, '1');
            $type = PackagingType::where('code', strtoupper($code))->first();
            if (! $type || (int) $qty < 1) {
                throw new InvalidArgumentException("vide « $rule » inconnu (déclarez d'abord l'emballage)");
            }
            $unit->packagings()->create(['packaging_type_id' => $type->id, 'quantity' => (int) $qty]);
        }
    }

    /** Référence du fournisseur si elle est libre, sinon dérivée du nom (unique dans l'entreprise). */
    private function reference(string $code, string $name): string
    {
        $base = $code !== '' ? strtoupper($code) : (strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', Str::ascii($name)), 0, 12)) ?: 'PRD');
        $reference = $base;
        for ($i = 2; Product::where('reference', $reference)->exists(); $i++) {
            $reference = $base.'-'.$i;
        }

        return $reference;
    }

    /** @param class-string<Supplier|Customer> $class */
    private function party(string $class, string $kind, array $row, string $name, callable $count): void
    {
        $model = $class::where('name', $name)->first();
        $phone = trim((string) ($row['telephone'] ?? '')) ?: null;
        if ($model) {
            if ($phone && ! $model->phone) {
                $model->update(['phone' => $phone]);
            }
            $count($kind.'s', false);

            return;
        }
        $class::create(['name' => $name, 'phone' => $phone]);
        $count($kind.'s', true);
    }
}
