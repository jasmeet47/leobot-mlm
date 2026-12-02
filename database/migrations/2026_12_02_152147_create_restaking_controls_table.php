<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restaking_controls', function (Blueprint $t): void {
            $t->id();
            $t->boolean('enabled')->default(false);
            $t->decimal('minimum_amount', 20, 8)->default(10);
            $t->decimal('maximum_amount', 20, 8)->default(1000);
            $t->timestamps();
        });
        DB::table('restaking_controls')->insert(['id' => 1, 'enabled' => false, 'minimum_amount' => '10', 'maximum_amount' => '1000', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('commission_restakes', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('staking_position_id')->unique()->constrained('staking_positions');
            $t->string('request_key', 100)->unique();
            $t->decimal('amount', 20, 8);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commission_restakes');
        Schema::dropIfExists('restaking_controls');
    }
};
