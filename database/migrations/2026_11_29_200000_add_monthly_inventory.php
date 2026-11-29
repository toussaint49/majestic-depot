<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inventaire mensuel : les emballages sont le capital de l'entreprise (jamais consignés ni
 * prêtés). On compte les casiers vides par format ; les casiers pleins se déduisent du
 * comptage des boissons. Un casier a une valeur (3 600 F en moyenne) pour chiffrer le capital.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packaging_types', function (Blueprint $table) {
            $table->unsignedInteger('unit_value')->default(0)->after('code'); // valeur d'un emballage (capital)
        });
        // Casiers du catalogue (codes CA…) : 3 600 F, casier avec ses bouteilles, tous fournisseurs.
        DB::table('packaging_types')->where('code', 'like', 'CA%')->update(['unit_value' => 3600]);

        Schema::table('inventory_lines', function (Blueprint $table) {
            $table->decimal('purchase_cost', 14, 4)->nullable()->after('unit_cost'); // coût saisi (stock initial), par unité de base
        });

        Schema::table('inventories', function (Blueprint $table) {
            $table->json('packaging_summary')->nullable()->after('notes'); // écarts d'emballages figés à la validation
        });

        Schema::create('inventory_packaging_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('inventory_id')->constrained()->cascadeOnDelete();
            $table->foreignId('crate_type_id')->constrained('packaging_types')->restrictOnDelete();
            $table->foreignId('bottle_type_id')->nullable()->constrained('packaging_types')->restrictOnDelete();
            $table->unsignedInteger('bottles_per_crate')->default(0);
            $table->unsignedInteger('empty_crates')->default(0);
            $table->unsignedInteger('missing_bottles')->default(0); // bouteilles manquantes ou cassées dans ces casiers
            $table->timestamps();
            $table->unique(['inventory_id', 'crate_type_id', 'bottle_type_id'], 'inv_pkg_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_packaging_lines');
        Schema::table('inventories', fn (Blueprint $t) => $t->dropColumn('packaging_summary'));
        Schema::table('inventory_lines', fn (Blueprint $t) => $t->dropColumn('purchase_cost'));
        Schema::table('packaging_types', fn (Blueprint $t) => $t->dropColumn('unit_value'));
    }
};
