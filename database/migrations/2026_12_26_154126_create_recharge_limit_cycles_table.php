
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recharge_limit_cycles', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();

            $table->dateTime('cycle_started_at');
            $table->dateTime('cycle_ends_at');

            $table->unsignedBigInteger('limit_paise')->default(100000);
            $table->unsignedBigInteger('used_paise')->default(0);

            $table->timestamps();

            $table->index(['user_id', 'cycle_ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recharge_limit_cycles');
    }
};
