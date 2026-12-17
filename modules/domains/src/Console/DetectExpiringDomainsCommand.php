<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains\Console;

use Agovena\Modules\Domains\Enums\DomainRegistrationStatus;
use Agovena\Modules\Domains\Models\DomainRegistration;
use Agovena\Modules\Domains\Webhooks\DomainsWebhooks;
use Illuminate\Console\Command;

final class DetectExpiringDomainsCommand extends Command
{
    protected $signature = 'agovena:detect-expiring-domains {--limit=500}';

    protected $description = 'Send domain.expiring_soon once for each active domain that expires within 30 days.';

    public function handle(): int
    {
        $now = now();
        $sent = 0;

        DomainRegistration::query()
            ->whereIn('status', [DomainRegistrationStatus::Active, DomainRegistrationStatus::RenewalDue])
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', $now)
            ->where('expires_at', '<=', $now->copy()->addDays(DomainsWebhooks::EXPIRING_WITHIN_DAYS))
            ->orderBy('expires_at')
            ->limit(max(1, (int) $this->option('limit')))
            ->get()
            ->each(function (DomainRegistration $registration) use ($now, &$sent): void {
                $expiresAt = $registration->expires_at;
                if ($expiresAt === null) {
                    return;
                }

                // One message per expiry date: a renewal moves the date and arms the next one.
                DomainsWebhooks::publishOnce(
                    'domain.expiring_soon',
                    'domain:'.$registration->id.':'.$expiresAt->format('Y-m-d'),
                    DomainsWebhooks::payload($registration) + ['days_left' => max(0, (int) floor($now->diffInDays($expiresAt)))],
                );
                $sent++;
            });

        $this->info($sent.' domain(s) checked.');

        return self::SUCCESS;
    }
}
