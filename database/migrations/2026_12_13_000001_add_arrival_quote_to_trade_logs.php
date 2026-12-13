<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Execution quality (2026-12-13): Binance's book price at the moment a
 * signal reached the engine, and an index that lets the page find a signal's
 * fills by time.
 *
 * - arrival_bid / arrival_ask  the coin's best bid and ask on Binance
 *   mainnet, read by the engine right after it accepted the signal
 *   (binance_abcd/arrival_quote.py). Their middle is the "price at arrival":
 *   a fill measured against it shows our own slippage, and the signal's
 *   price measured against it shows how far the market moved while the
 *   alert was on its way. NULL for other venues, retries, rejected copies,
 *   a failed read, and every row before this column.
 * - arrival_quote_ms  when the book was read, in ms after the signal arrived.
 *
 * exchange_fee_receipts gets (exchange, kind, charged_at): the page reads
 * every fill in a date window, and the table's only time index starts with
 * api_key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trade_logs', function (Blueprint $table) {
            $table->decimal('arrival_bid', 30, 10)->nullable()->after('ack_ms')
                ->comment("Binance's best bid when the signal arrived");
            $table->decimal('arrival_ask', 30, 10)->nullable()->after('arrival_bid')
                ->comment("Binance's best ask when the signal arrived");
            $table->decimal('arrival_quote_ms', 10, 1)->nullable()->after('arrival_ask')
                ->comment('When that book was read, ms after the signal arrived');
        });

        Schema::table('exchange_fee_receipts', function (Blueprint $table) {
            $table->index(['exchange', 'kind', 'charged_at'], 'idx_exchange_fee_receipts_exchange_kind_charged');
        });
    }

    public function down(): void
    {
        Schema::table('exchange_fee_receipts', function (Blueprint $table) {
            $table->dropIndex('idx_exchange_fee_receipts_exchange_kind_charged');
        });

        Schema::table('trade_logs', function (Blueprint $table) {
            $table->dropColumn(['arrival_bid', 'arrival_ask', 'arrival_quote_ms']);
        });
    }
};
