<?php

namespace App\Console\Commands;

use App\Services\Billing\CardReversals;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\RateLimitException;

/**
 * Alert the team about card refunds and disputes (CardReversals). Read-only at
 * Stripe, live money only, safe to run by hand at any time.
 */
class PaymentsCheckReversals extends Command
{
    protected $signature = 'payments:check-reversals';

    protected $description = 'Alert the team when a card payment was refunded or disputed in Stripe';

    public function handle(CardReversals $reversals): int
    {
        try {
            $this->info('New refunds / disputes reported: '.$reversals->check());
        } catch (ApiConnectionException|RateLimitException $e) {
            // Stripe did not answer. Every run reads the last two weeks, so
            // the next one catches up; not worth an error alert.
            Log::warning('payments:check-reversals: Stripe did not answer.', ['error' => $e->getMessage()]);
            $this->warn('Stripe did not answer; the next run tries again.');
        } catch (ApiErrorException $e) {
            Log::error('payments:check-reversals: Stripe refused the request.', ['error' => $e->getMessage()]);
            $this->error('Stripe refused the request: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
