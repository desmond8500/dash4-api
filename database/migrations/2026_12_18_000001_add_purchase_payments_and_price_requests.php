<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Achats, suite (18/12/2026) :
 *  - demande de prix : statut « Demande de prix » avant la commande, numéro DP-2026-0001 ;
 *  - paiements fournisseurs : plusieurs règlements par achat, reste à payer, statut de paiement ;
 *    le bilan compte désormais les paiements (et plus les réceptions) ;
 *  - réception depuis le mobile : `client_uuid` pour ne pas réceptionner deux fois ;
 *  - e-mails envoyés au fournisseur (historique commun `quote_emails`).
 *
 * Reprise : chaque réception existante devient un paiement « Autre » à sa date et à sa valeur
 * (prix d'achat, TVA comprise), pour que le bilan des périodes passées ne change pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->string('price_request_number', 50)->nullable()->unique()->after('number');
            $table->date('price_requested_at')->nullable()->after('status');
            $table->bigInteger('paid_amount')->default(0)->after('total');
            $table->string('payment_status', 10)->default('unpaid')->after('paid_amount');
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_uuid')->nullable()->unique();
            $table->foreignId('purchase_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('amount');
            $table->date('paid_at');
            $table->string('method', 20);
            $table->string('reference')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index('paid_at');
        });

        Schema::table('purchase_receptions', function (Blueprint $table) {
            $table->uuid('client_uuid')->nullable()->unique()->after('id');
        });

        Schema::table('quote_emails', function (Blueprint $table) {
            $table->foreignId('purchase_id')->nullable()->constrained()->cascadeOnDelete();
        });

        $this->backfillPayments();
    }

    private function backfillPayments(): void
    {
        $now = now();
        DB::table('purchases')->where('status', '!=', 'cancelled')
            ->whereExists(fn ($q) => $q->from('purchase_receptions')->whereColumn('purchase_receptions.purchase_id', 'purchases.id'))
            ->chunkById(200, function ($purchases) use ($now) {
                foreach ($purchases as $purchase) {
                    $costs = DB::table('purchase_lines')->where('purchase_id', $purchase->id)->pluck('unit_cost', 'id');
                    $vat = $purchase->tax_mode === 'vat' ? (float) $purchase->vat_rate : 0;
                    $paid = 0;
                    foreach (DB::table('purchase_receptions')->where('purchase_id', $purchase->id)->orderBy('received_at')->get() as $reception) {
                        $lines = json_decode((string) $reception->lines, true) ?: [];
                        $net = collect($lines)->sum(fn ($l) => (float) ($l['quantity'] ?? 0) * (float) ($costs[$l['purchase_line_id'] ?? 0] ?? 0));
                        $amount = (int) round($net * (1 + $vat / 100));
                        if ($amount <= 0) {
                            continue;
                        }
                        DB::table('purchase_payments')->insert([
                            'purchase_id' => $purchase->id,
                            'amount' => $amount,
                            'paid_at' => substr((string) $reception->received_at, 0, 10),
                            'method' => 'other',
                            'note' => 'Repris de la réception (avant le suivi des paiements fournisseurs).',
                            'created_by' => $reception->received_by,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                        $paid += $amount;
                    }
                    $total = (int) $purchase->total;
                    DB::table('purchases')->where('id', $purchase->id)->update([
                        'paid_amount' => $paid,
                        'payment_status' => $paid <= 0 ? 'unpaid' : ($paid >= $total ? 'paid' : 'partial'),
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('quote_emails', fn (Blueprint $table) => $table->dropConstrainedForeignId('purchase_id'));
        Schema::table('purchase_receptions', fn (Blueprint $table) => $table->dropColumn('client_uuid'));
        Schema::dropIfExists('purchase_payments');
        Schema::table('purchases', function (Blueprint $table) {
            $table->dropUnique(['price_request_number']);
            $table->dropColumn(['price_request_number', 'price_requested_at', 'paid_amount', 'payment_status']);
        });
    }
};
