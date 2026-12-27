<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_tickets', function (Blueprint $table): void {
            // The row in `payment_refunds` this ticket was paid back with. When
            // that refund fails after all, this is the ticket it was for.
            $table->unsignedBigInteger('refund_id')->nullable()->index();
            // The last one came to nothing, and nobody has seen to it yet.
            $table->boolean('refund_failed')->default(false);
            // When its code was last sent. An e-mail leaves out a ticket whose
            // refund is under way. Nobody reads the column of the same name on
            // the order any more. It stays for now: a queue worker that still
            // runs the old version writes it, and would send everything again
            // if that failed.
            $table->dateTime('mailed_at')->nullable();
        });

        Schema::table('ticket_orders', function (Blueprint $table): void {
            // Several things can be wrong at once.
            $table->string('problem', 191)->nullable()->change();
            // What the seller has paid back by hand, past the provider.
            $table->unsignedInteger('settled_cent')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('event_tickets', function (Blueprint $table): void {
            $table->dropIndex(['refund_id']);
            $table->dropColumn(['refund_id', 'refund_failed', 'mailed_at']);
        });
        Schema::table('ticket_orders', fn (Blueprint $table) => $table->dropColumn('settled_cent'));
    }
};
