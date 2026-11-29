<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dépenses : argent sorti définitivement (communication, carburant, salaires, pannes,
 * internet, loyer, imprévus). Un ravitaillement n'est pas une dépense : il devient du stock.
 * Chaque dépense sort d'un compte de paiement ; l'annulation remet l'argent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('number', 30);
            $table->foreignId('depot_id')->constrained()->restrictOnDelete();
            $table->string('category', 30);
            $table->unsignedBigInteger('amount');
            $table->foreignId('payment_account_id')->constrained()->restrictOnDelete();
            $table->string('beneficiary')->nullable();
            $table->string('description')->nullable();
            $table->string('status', 20)->default('valid'); // valid, cancelled
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'number']);
            $table->index(['tenant_id', 'occurred_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
