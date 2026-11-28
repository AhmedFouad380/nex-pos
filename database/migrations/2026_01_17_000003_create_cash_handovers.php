<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * استلام نقدية الفرع: the drawer of a branch is one chain — each shift opens with what the one before it counted — and
 * a manager / the accountant takes its cash out now and then, receiving every closed shift since the last time at
 * once. A receipt may also be taken out of a shift still open (it lowers that shift's expected cash).
 * The per-shift receipts made so far move into this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_handovers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('received_at');
            $table->decimal('drawer_cash', 18, 4); // what the drawer should have held at that moment
            $table->decimal('amount', 18, 4);      // taken out
            $table->decimal('kept_float', 18, 4)->default(0); // left in the drawer
            $table->foreignId('to_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('account_transfer_id')->nullable()->constrained('account_transfers')->nullOnDelete();
            $table->foreignId('cash_session_id')->nullable()->constrained('cash_sessions')->nullOnDelete(); // the open shift it was taken from
            $table->text('note')->nullable();
            $table->dateTime('voided_at')->nullable();
            $table->timestamps();
            $table->index(['location_id', 'received_at']);
        });

        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->foreignId('cash_handover_id')->nullable()->constrained('cash_handovers')->nullOnDelete();
            $table->foreignId('previous_session_id')->nullable()->constrained('cash_sessions')->nullOnDelete(); // the drawer came from it
            $table->decimal('found_cash', 18, 4)->nullable(); // what the cashier found on opening, when not what was handed over
        });

        foreach (DB::table('cash_sessions')->whereNotNull('received_at')->get() as $session) {
            $id = DB::table('cash_handovers')->insertGetId([
                'location_id' => DB::table('cash_registers')->where('id', $session->cash_register_id)->value('location_id'),
                'received_by' => $session->received_by, 'received_at' => $session->received_at,
                'drawer_cash' => $session->counted_cash ?? 0, 'amount' => $session->received_amount ?? 0, 'kept_float' => $session->kept_float ?? 0,
                'to_account_id' => $session->received_account_id, 'account_transfer_id' => $session->account_transfer_id,
                'note' => $session->received_note, 'created_at' => $session->received_at, 'updated_at' => $session->received_at,
            ]);
            DB::table('cash_sessions')->where('id', $session->id)->update(['cash_handover_id' => $id]);
        }

        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('received_by');
            $table->dropConstrainedForeignId('received_account_id');
            $table->dropConstrainedForeignId('account_transfer_id');
            $table->dropColumn(['received_at', 'received_amount', 'kept_float', 'received_note']);
        });
    }

    public function down(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_handover_id');
            $table->dropConstrainedForeignId('previous_session_id');
            $table->dropColumn('found_cash');
            $table->dateTime('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('received_amount', 18, 4)->nullable();
            $table->decimal('kept_float', 18, 4)->nullable();
            $table->foreignId('received_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->foreignId('account_transfer_id')->nullable()->constrained('account_transfers')->nullOnDelete();
            $table->text('received_note')->nullable();
        });
        Schema::dropIfExists('cash_handovers');
    }
};
