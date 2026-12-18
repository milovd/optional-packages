<?php

declare(strict_types=1);

namespace Agovena\Modules\Domains\Catalog;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Every domain product needs an active, required "domain_name" purchase option: the domain
 * search puts the chosen name in that cart selection, and the option validator only keeps
 * selections a product declares. Without it the name was dropped, the line had no quote and
 * the checkout showed an empty cart right after "Domain selected".
 *
 * Uses the query builder so the backfill migration can share it without booting models.
 */
final class DomainNameOption
{
    public const KEY = 'domain_name';

    public function ensureFor(int $productId): void
    {
        $existing = DB::table('product_options')
            ->where('product_id', $productId)
            ->where('key', self::KEY)
            ->first(['id', 'is_active', 'is_required']);

        $now = Carbon::now();
        if ($existing !== null) {
            if (! (bool) $existing->is_active || ! (bool) $existing->is_required) {
                DB::table('product_options')->where('id', $existing->id)->update([
                    'is_active' => true,
                    'is_required' => true,
                    'updated_at' => $now,
                ]);
            }

            return;
        }

        DB::table('product_options')->insert([
            'product_id' => $productId,
            'key' => self::KEY,
            'label' => __('domains::storefront.search_label'),
            'type' => 'text',
            'is_required' => true,
            'is_active' => true,
            'sort' => 0,
            'price_adjustment_amount' => 0,
            'constraints' => json_encode(['minlength' => 4]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function ensureForAllDomainProducts(): void
    {
        DB::table('product_capabilities')
            ->where('capability', 'domain_registration')
            ->orderBy('product_id')
            ->pluck('product_id')
            ->each(fn (mixed $productId) => $this->ensureFor((int) $productId));
    }
}
