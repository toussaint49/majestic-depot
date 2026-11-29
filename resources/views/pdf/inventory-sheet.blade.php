@php($money = fn ($v) => $v === null ? '' : number_format((float) $v, 0, ',', ' '))
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 20pt 22pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #111; }
    h1 { font-size: 13pt; margin: 0; } h2 { font-size: 10pt; margin: 12pt 0 4pt; }
    table { width: 100%; border-collapse: collapse; }
    .t th, .t td { border: 1px solid #555; padding: 3pt 4pt; }
    .t th { background: #e8e8e8; font-size: 7.5pt; }
    .t td { height: 15pt; }
    .r { text-align: right; } .c { text-align: center; } .muted { color: #555; } .pre { background: #f4f4f4; }
    .grp td { background: #dcdcdc; font-weight: bold; height: 12pt; }
    .tot td { font-weight: bold; }
    .head td { border: none; padding: 0; vertical-align: top; }
    .note { font-size: 7.5pt; color: #333; margin-top: 4pt; }
    .page { page-break-after: always; }
    .sign td { border: none; padding-top: 22pt; }
</style>
</head>
<body>
<div class="page">
    <table class="head"><tr>
        <td><h1>{{ $tenant->name }} — Inventaire mensuel</h1><div class="muted">{{ $depot->name }} · Emballages (capital)</div></td>
        <td class="r">Date : ......../......../................<br>Compté par : ........................................</td>
    </tr></table>

    <h2>1. Casiers vides, par format</h2>
    <table class="t">
        <thead><tr>
            <th style="width:46%">Format (casier · bouteilles)</th><th style="width:9%">Bouteilles par casier</th>
            <th style="width:15%">Casiers vides comptés</th><th style="width:15%">Bouteilles manquantes / cassées</th><th style="width:15%">Observations</th>
        </tr></thead>
        <tbody>
            @foreach($formats as $f)
                <tr><td>{{ $f['label'] }}</td><td class="c">{{ $f['per_crate'] }}</td><td></td><td></td><td></td></tr>
            @endforeach
            @for($i = 0; $i < 2; $i++)
                <tr><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
        </tbody>
    </table>
    <div class="note">Un casier compte avec ses bouteilles. Les casiers pleins se comptent page suivante, avec les boissons.</div>

    <h2>2. Récapitulatif par type de casier (capital)</h2>
    <table class="t">
        <thead>
            <tr>
                <th rowspan="2" style="width:22%">Type de casier</th><th rowspan="2" style="width:9%">Valeur d'un casier (F)</th>
                <th colspan="3">Selon le système</th><th colspan="3">Compté</th>
                <th rowspan="2" style="width:7%">Écart</th><th rowspan="2" style="width:12%">Capital compté (F)</th>
            </tr>
            <tr>
                <th style="width:7%">Vides</th><th style="width:7%">Pleins</th><th style="width:7%">Total</th>
                <th style="width:7%">Vides (total 1)</th><th style="width:7%">Pleins (page 2)</th><th style="width:7%">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($crates as $c)
                <tr>
                    <td>{{ $c['type']->name }}</td><td class="r pre">{{ $c['unit_value'] ? $money($c['unit_value']) : 'à fixer' }}</td>
                    <td class="r pre">{{ $c['empty'] }}</td><td class="r pre">{{ $c['full'] }}</td><td class="r pre"><b>{{ $c['total'] }}</b></td>
                    <td></td><td></td><td></td><td></td><td></td>
                </tr>
            @endforeach
            <tr class="tot">
                <td colspan="2" class="r">Total</td>
                <td class="r pre">{{ $crates->sum('empty') }}</td><td class="r pre">{{ $crates->sum('full') }}</td><td class="r pre">{{ $crates->sum('total') }}</td>
                <td></td><td></td><td></td><td></td><td></td>
            </tr>
        </tbody>
    </table>
    <div class="note">
        Capital emballages selon le système : <b>{{ $money($crates->sum('value')) }} F</b>.
        Écart = total compté − total système. Un écart négatif = casiers manquants (casse, vol, vente en cachette).
    </div>
</div>

<div>
    <table class="head"><tr>
        <td><h1>{{ $tenant->name }} — Inventaire mensuel</h1><div class="muted">{{ $depot->name }} · Boissons (casiers et packs pleins)</div></td>
        <td class="r">Date : ......../......../................<br>Compté par : ........................................</td>
    </tr></table>

    <h2>3. Stock de boissons</h2>
    <table class="t">
        <thead><tr>
            <th style="width:27%">Produit</th><th style="width:12%">Format</th><th style="width:9%">Système</th>
            <th style="width:10%">Pleins comptés</th><th style="width:9%">Bouteilles en plus</th><th style="width:8%">Écart</th>
            <th style="width:12%">Prix d'achat d'un casier (F)</th><th style="width:13%">Valeur (F)</th>
        </tr></thead>
        <tbody>
            @foreach($products as $group => $rows)
                <tr class="grp"><td colspan="8">{{ $group }}</td></tr>
                @foreach($rows as $p)
                    <tr>
                        <td>{{ $p['name'] }}</td><td class="muted">{{ $p['unit'] }}</td><td class="r pre">{{ $p['expected'] }}</td>
                        <td></td><td></td><td></td><td class="r {{ $p['cost'] ? 'pre' : '' }}">{{ $money($p['cost']) }}</td><td></td>
                    </tr>
                @endforeach
            @endforeach
            <tr class="grp"><td colspan="8">Autres produits (à ajouter au catalogue)</td></tr>
            @for($i = 0; $i < $extraRows; $i++)
                <tr><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
            <tr class="tot"><td colspan="7" class="r">Valeur totale du stock de boissons</td><td></td></tr>
        </tbody>
    </table>
    <div class="note">
        Système = stock théorique en casiers (« 3 + 4 btl » = 3 casiers et 4 bouteilles). Valeur selon le système : <b>{{ $money($stockValue) }} F</b>.
        Le prix d'achat n'est à remplir que pour les produits sans prix (inventaire de départ) : il sert au calcul des bénéfices.
    </div>
    <table class="sign"><tr>
        <td>Compté par : ...................................................</td>
        <td>Vérifié par : ...................................................</td>
        <td>Signature du propriétaire : ......................................</td>
    </tr></table>
</div>
</body>
</html>
