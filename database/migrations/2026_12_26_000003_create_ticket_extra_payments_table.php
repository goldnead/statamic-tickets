<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Payments for an order that had been paid before. Written down once,
        // so that a mark somebody has taken off does not come back.
        Schema::create('ticket_extra_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('payment_id')->primary();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_extra_payments');
    }
};
