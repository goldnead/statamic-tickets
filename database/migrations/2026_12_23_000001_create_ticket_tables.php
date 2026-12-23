<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who sells. A site can have many (every choir on a platform), so the
        // seller is a row from the first version and never "the site".
        Schema::create('ticket_sellers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('brand_id')->index();
            $table->uuid()->unique();
            $table->string('name', 191);
            $table->text('address');
            $table->string('email', 191);
            $table->string('phone', 64)->nullable();
            $table->string('tax_note', 255)->nullable();
            // Where the money goes. `site`: the payment account of this site
            // belongs to this seller. Null: no account yet, free tickets only.
            $table->string('payout', 32)->nullable();
            // The host's own record behind the seller, a team for example.
            $table->string('owner_type', 100)->nullable();
            $table->string('owner_id', 64)->nullable();
            $table->timestamps();

            $table->unique(['owner_type', 'owner_id']);
        });

        Schema::create('ticket_sales', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('brand_id')->index();
            $table->uuid()->unique();
            // Restricted, not cascading: deleting a date must not take the
            // proof of who paid for it along.
            $table->foreignId('occurrence_id')->unique()->constrained('event_occurrences')->restrictOnDelete();
            $table->foreignId('seller_id')->constrained('ticket_sellers')->restrictOnDelete();
            $table->unsignedInteger('capacity');
            $table->unsignedInteger('taken')->default(0);
            $table->unsignedSmallInteger('max_per_order')->nullable();
            $table->boolean('is_open')->default(true);
            $table->text('note')->nullable();
            // Part of the signed check-in link. Counting up locks out every
            // phone that has the old one.
            $table->unsignedInteger('door_version')->default(1);
            $table->timestamps();
        });

        Schema::create('ticket_types', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sale_id')->constrained('ticket_sales')->cascadeOnDelete();
            $table->uuid()->unique();
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('price_cent');
            // Null: only the room limits this type.
            $table->unsignedInteger('quota')->nullable();
            $table->unsignedInteger('taken')->default(0);
            $table->dateTime('available_from')->nullable();
            $table->dateTime('available_until')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('ticket_orders', function (Blueprint $table): void {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('sale_id')->constrained('ticket_sales')->restrictOnDelete();
            $table->string('status', 16);
            // Set while the order waits for its payment. Two identical requests
            // from one browser meet at this index, and one order remains.
            $table->char('open_key', 64)->nullable()->unique();
            $table->char('buyer_key', 64)->nullable()->index();
            $table->unsignedBigInteger('payment_id')->nullable()->index();
            // What somebody has to look at, until they have.
            $table->string('problem', 32)->nullable();
            $table->string('name', 191)->nullable();
            $table->string('email', 191)->nullable()->index();
            $table->string('locale', 12)->nullable();
            $table->unsignedInteger('total_cent');
            $table->char('currency', 3);
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('mailed_at')->nullable();
            $table->dateTime('erased_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'expires_at']);
        });

        Schema::create('event_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained('ticket_orders')->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained('ticket_sales')->restrictOnDelete();
            $table->foreignId('type_id')->constrained('ticket_types')->restrictOnDelete();
            $table->char('code', 32)->unique();
            $table->string('status', 16);
            $table->unsignedInteger('price_cent');
            $table->dateTime('checked_in_at')->nullable();
            $table->dateTime('refund_requested_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 32)->nullable();
            $table->timestamps();

            $table->index(['sale_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_tickets');
        Schema::dropIfExists('ticket_orders');
        Schema::dropIfExists('ticket_types');
        Schema::dropIfExists('ticket_sales');
        Schema::dropIfExists('ticket_sellers');
    }
};
