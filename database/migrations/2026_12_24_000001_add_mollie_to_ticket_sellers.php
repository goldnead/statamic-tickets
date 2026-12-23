<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_sellers', function (Blueprint $table): void {
            // The seller's own Mollie account, encrypted as a whole: it holds
            // the keys that move their money.
            $table->text('mollie')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_sellers', function (Blueprint $table): void {
            $table->dropColumn('mollie');
        });
    }
};
