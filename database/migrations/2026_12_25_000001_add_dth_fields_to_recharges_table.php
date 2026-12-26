<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recharges', function (Blueprint $table) {
            // mobile | dth
            $table->string('service', 20)->default('mobile')->after('order_id');
            // DTH customer ID / VC number 10 digits se lamba bhi ho sakta hai
            $table->string('number', 64)->change();
        });
    }

    public function down(): void
    {
        Schema::table('recharges', function (Blueprint $table) {
            $table->dropColumn('service');
            $table->string('number', 10)->change();
        });
    }
};
