<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recharges', function (Blueprint $table) {
            $table->timestamp('anb_debited_at')->nullable()->after('anb_rate'); // kab balance se ANB kata gaya
        });

        // Purane orders me ANB recharge banate waqt hi kata (hold) gaya tha.
        // Unke liye anb_debited_at set kar do, taaki fail par ANB wapas ho sake
        // aur success par dobara kata na jaye.
        DB::table('recharges')
            ->whereIn('status', ['processing', 'unknown', 'success'])
            ->whereNull('refunded_at')
            ->update(['anb_debited_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('recharges', function (Blueprint $table) {
            $table->dropColumn(['anb_debited_at']);
        });
    }
};
