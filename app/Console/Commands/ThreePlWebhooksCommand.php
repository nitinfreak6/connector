<?php

namespace App\Console\Commands;

use App\Models\EcomAccount;
use App\Services\ConnectorAccountContext;
use App\Services\Ecom\EcomInterface;
use App\Services\Ecom\ThreePl\ThreePlEcomAdapter;
use Illuminate\Console\Command;

/**
 * Sets up the webhooks of 3PL accounts whose 3PL has an API for it (ShipBob, Jetpack).
 * The webhook address and signing secret are saved on the account, so nothing is
 * typed by hand. For 3PLs without that API (WareIQ) it says where to enter the address.
 *
 *   php artisan threepl:webhooks            register for every active 3PL account
 *   php artisan threepl:webhooks 35         one account
 *   php artisan threepl:webhooks --list     show the 3PL's subscriptions
 *   php artisan threepl:webhooks --remove   remove the account's subscription
 */
class ThreePlWebhooksCommand extends Command
{
    protected $signature = 'threepl:webhooks
                            {account? : 3PL account id; default all active 3PL accounts}
                            {--list   : Show the subscriptions at the 3PL}
                            {--remove : Remove the account\'s subscription}';

    protected $description = 'Register, list or remove the 3PL webhook subscription of 3PL accounts';

    public function handle(ConnectorAccountContext $context): int
    {
        $accounts = EcomAccount::forDriver('3pl')->active()
            ->when($this->argument('account'), fn ($q, $id) => $q->where('id', $id))
            ->get();

        if ($accounts->isEmpty()) {
            $this->warn('No active 3PL account found.');

            return self::FAILURE;
        }

        $failed = false;

        foreach ($accounts as $account) {
            $this->line("{$account->name} (#{$account->id})");
            $context->setEcomAccount($account);

            try {
                // Resolved per account: the active account decides which 3PL it talks to.
                $adapter = app(EcomInterface::class);
                if (!$adapter instanceof ThreePlEcomAdapter) {
                    throw new \RuntimeException('This account is not set up as a 3PL.');
                }

                if ($this->option('list')) {
                    $rows = $adapter->listWebhooks();
                    $rows === []
                        ? $this->line('  No subscriptions (or this 3PL has no webhook API).')
                        : $this->table(['ID', 'Events', 'Address'], array_map(fn ($w) => [$w['id'], $w['topic'], $w['address']], $rows));
                } elseif ($this->option('remove')) {
                    $adapter->unregisterAllWebhooks();
                    $this->info('  Subscription removed.');
                } else {
                    $registered = $adapter->registerWebhooks([]);
                    $this->info('  Subscribed: ' . implode(', ', array_column($registered, 'topic')) . '.');
                    $this->line('  Address: ' . ThreePlEcomAdapter::webhookUrl($account->id));
                    $this->line('  The signing secret is saved on the account.');
                }
            } catch (\Throwable $e) {
                $failed = true;
                $this->error('  ' . $e->getMessage());
            } finally {
                $context->clear();
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
