<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
            // When its code was last sent. It was on the order before, but an
            // e-mail leaves out a ticket whose refund is under way.
            $table->dateTime('mailed_at')->nullable();
        });

        DB::table('event_tickets')->update(['mailed_at' => DB::table('ticket_orders')->select('mailed_at')
            ->whereColumn('ticket_orders.id', 'event_tickets.order_id')]);

        Schema::table('ticket_orders', function (Blueprint $table): void {
            // Several things can be wrong at once.
            $table->string('problem', 191)->nullable()->change();
            // What the seller has paid back by hand, past the provider.
            $table->unsignedInteger('settled_cent')->default(0);
            $table->dropColumn('mailed_at');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_orders', function (Blueprint $table): void {
            $table->dropColumn('settled_cent');
            $table->dateTime('mailed_at')->nullable();
        });

        DB::table('ticket_orders')->update(['mailed_at' => DB::table('event_tickets')->selectRaw('max(mailed_at)')
            ->whereColumn('event_tickets.order_id', 'ticket_orders.id')]);

        Schema::table('event_tickets', function (Blueprint $table): void {
            $table->dropIndex(['refund_id']);
            $table->dropColumn(['refund_id', 'refund_failed', 'mailed_at']);
        });
    }
};
