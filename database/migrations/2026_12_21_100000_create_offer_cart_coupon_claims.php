<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offer_cart_coupon_claims', function (Blueprint $table) {
            $table->unsignedBigInteger('payment_id')->primary();
            $table->unsignedBigInteger('coupon_id');
            $table->timestamp('released_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offer_cart_coupon_claims');
    }
};
