<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Crédit de départ : ce qu'un client devait déjà avant la mise en service de l'application.
 * Enregistré comme une « vente » sans produits (is_opening), pour que les règlements et les
 * relevés fonctionnent, mais exclu du chiffre d'affaires et du bénéfice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->boolean('is_opening')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('sales', fn (Blueprint $t) => $t->dropColumn('is_opening'));
    }
};
