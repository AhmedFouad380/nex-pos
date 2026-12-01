<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * An income account the cashier may take money on from the till (a receipt voucher on the shift): "other income" to
 * start with; the chart of accounts ticks more. The permission goes to the roles that already move cash in the till.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->boolean('in_pos')->default(false)->after('is_active');
        });
        DB::table('accounts')->where('type', 'income')->where('sub_type', 'other_income')->where('is_postable', true)->update(['in_pos' => true]);

        $now = now();
        DB::table('permissions')->insertOrIgnore(['name' => 'pos.income_receipt', 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now]);
        $permission = DB::table('permissions')->where('name', 'pos.income_receipt')->where('guard_name', 'web')->value('id');
        $cash = DB::table('permissions')->where('name', 'cash_movements.create')->where('guard_name', 'web')->value('id');
        if ($permission && $cash) {
            DB::table('role_has_permissions')->insertOrIgnore(DB::table('role_has_permissions')->where('permission_id', $cash)->pluck('role_id')
                ->map(fn ($role) => ['permission_id' => $permission, 'role_id' => $role])->all());
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', 'pos.income_receipt')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('in_pos');
        });
    }
};
