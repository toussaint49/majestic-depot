<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Majoration ponctuelle d'un prix de vente (stock acheté hors fournisseur habituel,
 * sans ristourne…) : montant par conditionnement vendu et motif obligatoire.
 * unit_price inclut la majoration ; surcharge permet de la retrouver dans les rapports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->unsignedInteger('surcharge')->default(0)->after('unit_price');
            $table->string('surcharge_reason')->nullable()->after('surcharge');
        });
    }

    public function down(): void
    {
        Schema::table('sale_lines', function (Blueprint $table) {
            $table->dropColumn(['surcharge', 'surcharge_reason']);
        });
    }
};
