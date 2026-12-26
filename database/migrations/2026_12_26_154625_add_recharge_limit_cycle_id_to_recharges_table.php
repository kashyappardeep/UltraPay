
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recharges', function (Blueprint $table) {
            $table->foreignId('recharge_limit_cycle_id')
                ->nullable()
                ->after('user_id')
                ->constrained('recharge_limit_cycles')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('recharges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recharge_limit_cycle_id');
        });
    }
};
