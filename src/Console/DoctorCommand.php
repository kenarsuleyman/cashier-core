<?php

namespace CashierCore\Console;

use CashierCore\Cashier;
use CashierCore\Contracts\ChecksHealth;
use CashierCore\Gateway\Data\HealthCheck;
use CashierCore\Gateway\GatewayManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Checks each gateway's configuration and connectivity.
 *
 *     php artisan cashier:doctor
 *     php artisan cashier:doctor --gateway=garanti --gateway=garanti:storeB
 */
class DoctorCommand extends Command
{
    protected $signature = 'cashier:doctor {--gateway=* : Gateways to check (default: every registered gateway)}';

    protected $description = 'Check gateway configuration and connectivity';

    public function handle(GatewayManager $manager): int
    {
        $gateways = $this->option('gateway') ?: array_values(array_diff($manager->registered(), ['fake']));

        if ($gateways === []) {
            $this->warn('No gateways are registered.');

            return self::FAILURE;
        }

        $failed = false;

        foreach ($gateways as $name) {
            $this->line("<options=bold>{$name}</>".($name === config('cashier.gateway') ? ' (default)' : ''));

            try {
                $gateway = Cashier::gateway($name);
                $checks = $gateway instanceof ChecksHealth
                    ? $gateway->healthCheck()
                    : [HealthCheck::warn('health check', 'The driver does not implement ChecksHealth.')];
            } catch (Throwable $e) {
                $checks = [HealthCheck::fail('configuration', $e->getMessage())];
            }

            foreach ($checks as $check) {
                $failed = $failed || ! $check->ok;
                $icon = match (true) {
                    ! $check->ok => '<fg=red>✗</>',
                    $check->warning => '<fg=yellow>!</>',
                    default => '<fg=green>✓</>',
                };

                $this->line("  {$icon} {$check->name}".($check->message !== '' ? ": {$check->message}" : ''));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
