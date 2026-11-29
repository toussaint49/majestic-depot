@php($money = fn ($v) => $v === null ? '' : number_format((int) $v, 0, ',', ' '))
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 18pt 22pt; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5pt; color: #111; }
    h1 { font-size: 13pt; margin: 0; } h2 { font-size: 10pt; margin: 10pt 0 4pt; }
    table { width: 100%; border-collapse: collapse; }
    th, td { border: 1px solid #555; padding: 3pt 4pt; }
    th { background: #e8e8e8; font-size: 7.5pt; }
    .grid td { height: 17pt; }
    .r { text-align: right; } .c { text-align: center; } .muted { color: #555; } .pre { background: #f4f4f4; }
    .head td { border: none; padding: 0; vertical-align: top; }
    .rules { font-size: 7.5pt; color: #333; margin-top: 4pt; }
    .page { page-break-after: always; }
    .box th, .box td { border: 1px solid #555; padding: 4pt; vertical-align: middle; }
    .box td { height: 15pt; }
    .stock td { padding: 1pt 4pt; font-size: 7.5pt; }
</style>
</head>
<body>
<div class="page">
    <table class="head"><tr>
        <td><h1>{{ $tenant->name }} — Fiche de ventes</h1><div class="muted">{{ $depot->name }}</div></td>
        <td class="r">Date : <b>{{ $date->translatedFormat('l d/m/Y') }}</b><br>Gérant : ................................................</td>
    </tr></table>

    <h2>1. Ventes de la journée (une ligne par produit vendu)</h2>
    <table class="grid">
        <thead><tr>
            <th style="width:3%">N°</th><th style="width:15%">Client</th><th style="width:16%">Produit</th>
            <th style="width:5%">Casiers</th><th style="width:5%">Demi</th><th style="width:7%">Majoration (F)</th>
            <th style="width:9%">Montant (F)</th><th style="width:8%">Espèces</th><th style="width:8%">MoMo / OM</th>
            <th style="width:8%">Crédit</th><th style="width:7%">Vides reçus (✓)</th><th style="width:9%">Motif majoration</th>
        </tr></thead>
        <tbody>
            @for($i = 1; $i <= $saleRows; $i++)
                <tr><td class="c muted">{{ $i }}</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
            <tr><td colspan="6" class="r"><b>Sous-total page 1</b></td><td></td><td></td><td></td><td></td><td colspan="2"></td></tr>
        </tbody>
    </table>
    <div class="rules">
        Écrire le nom du client pour tout crédit. Pas de vides, pas de vente. Majoration (200, 300, 500…) : toujours avec un motif.
        Espèces + MoMo/OM + Crédit = Montant.
    </div>
</div>

<div class="page">
    <table class="head"><tr>
        <td><h1>{{ $tenant->name }} — Fiche de ventes</h1><div class="muted">{{ $depot->name }}</div></td>
        <td class="r">Date : <b>{{ $date->translatedFormat('l d/m/Y') }}</b><br>Gérant : ................................................</td>
    </tr></table>

    <h2>1. Ventes de la journée (suite)</h2>
    <table class="grid">
        <thead><tr>
            <th style="width:3%">N°</th><th style="width:15%">Client</th><th style="width:16%">Produit</th>
            <th style="width:5%">Casiers</th><th style="width:5%">Demi</th><th style="width:7%">Majoration (F)</th>
            <th style="width:9%">Montant (F)</th><th style="width:8%">Espèces</th><th style="width:8%">MoMo / OM</th>
            <th style="width:8%">Crédit</th><th style="width:7%">Vides reçus (✓)</th><th style="width:9%">Motif majoration</th>
        </tr></thead>
        <tbody>
            @for($i = $saleRows + 1; $i <= 2 * $saleRows; $i++)
                <tr><td class="c muted">{{ $i }}</td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
            <tr><td colspan="6" class="r"><b>Sous-total page 2</b></td><td></td><td></td><td></td><td></td><td colspan="2"></td></tr>
            <tr><td colspan="6" class="r"><b>TOTAL DE LA JOURNÉE</b></td><td></td><td></td><td></td><td></td><td colspan="2"></td></tr>
        </tbody>
    </table>
    
</div>

<div class="page">
    <table class="head"><tr>
        <td><h1>{{ $tenant->name }} — Comptage du soir</h1><div class="muted">{{ $depot->name }}</div></td>
        <td class="r">Date : <b>{{ $date->translatedFormat('l d/m/Y') }}</b></td>
    </tr></table>

    <h2>2. Stock de boissons (en casiers ; les cases grises sont remplies par le système)</h2>
    <table class="stock">
        <thead><tr>
            <th style="width:24%">Produit</th><th style="width:9%">Prix casier / pack</th><th style="width:9%">Prix demi</th>
            <th style="width:11%">Stock matin</th><th style="width:11%">Arrivages</th>
            <th style="width:12%">Stock soir compté</th><th style="width:12%">Vendus (matin + arrivages − soir)</th><th style="width:12%">Observations</th>
        </tr></thead>
        <tbody>
            @foreach($rows as $row)
                <tr>
                    <td>{{ $row['name'] }}</td>
                    <td class="r pre">{{ $row['price'] > 0 ? $money($row['price']) : 'à fixer' }}</td>
                    <td class="r pre">{{ $money($row['half_price']) }}</td>
                    <td class="c pre">{{ $row['opening'] }}</td>
                    <td class="c pre">{{ $row['arrivals'] }}</td>
                    <td></td><td></td><td></td>
                </tr>
            @endforeach
        </tbody>
    </table>

</div>
<div>
    <table class="head"><tr>
        <td><h1>{{ $tenant->name }} — Vides et caisse</h1><div class="muted">{{ $depot->name }}</div></td>
        <td class="r">Date : <b>{{ $date->translatedFormat('l d/m/Y') }}</b></td>
    </tr></table>
    <table class="head" style="margin-top:6pt"><tr>
        <td style="width:58%; padding-right:10pt">
            <h2>3. Emballages vides</h2>
            <table class="box">
                <thead><tr><th>Emballage</th><th>Stock matin</th><th>Remis au fournisseur</th><th>Stock soir compté</th></tr></thead>
                <tbody>
                    @foreach($packaging as $p)
                        <tr><td>{{ $p['name'] }}</td><td class="c pre">{{ $p['opening'] }}</td><td class="c pre">{{ $p['out'] }}</td><td></td></tr>
                    @endforeach
                </tbody>
            </table>
        </td>
        <td style="width:42%">
            <h2>4. Caisse comptée</h2>
            <table class="box">
                <tbody>
                    @foreach($accounts as $account)
                        <tr><td style="width:60%">{{ $account }}</td><td></td></tr>
                    @endforeach
                    <tr><td>Dépenses payées (préciser)</td><td></td></tr>
                    <tr><td><b>Total crédits accordés</b></td><td></td></tr>
                </tbody>
            </table>
            <p style="margin-top:14pt">Signature du gérant : ..................................</p>
        </td>
    </tr></table>
</div>
</body>
</html>
