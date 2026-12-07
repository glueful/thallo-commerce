<?php

declare(strict_types=1);

namespace Thallo\Commerce\Shop;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Extensions\Commerce\Support\CommerceSettings;
use Glueful\Extensions\Commerce\Tax\TaxRateService;
use Glueful\Extensions\Commerce\Tenancy\CommerceTenantResolution;
use Thallo\Render\RenderContextExtension;

/**
 * How the storefront talks about tax (tax-inclusive prices design): whether the workspace's prices
 * include tax (`commerce.tax.prices_include_tax`, the same setting Commerce prices by) and whether
 * the store charges tax at all, so a price never says "incl. tax" in a store that charges none.
 *
 * Read per request, inside the workspace being served. Never throws: a settings or tax-rate
 * read failure answers as Commerce's own defaults would (tax exclusive, no tax charged).
 *
 * Every answer is preceded by a read of the workspace's {@see PriceDisplayGuard}, kept as a cache
 * guard of the render in progress, so a page that prints a price is refreshed when the mode or
 * the tax rate changes (shop pages are also guarded by {@see ShopPageCache} itself).
 */
final class ShopTaxDisplay
{
    private ?bool $chargesTax = null;
    private bool $guardObserved = false;

    public function __construct(private readonly ApplicationContext $context)
    {
    }

    public function pricesIncludeTax(): bool
    {
        $this->observePriceDisplayGuard();
        try {
            return CommerceSettings::pricesIncludeTax($this->context);
        } catch (\Throwable) {
            return false;
        }
    }

    /** A non-zero flat rate, or at least one tax rate in the workspace's rate table. */
    public function chargesTax(): bool
    {
        if ($this->chargesTax !== null) {
            return $this->chargesTax;
        }
        $this->observePriceDisplayGuard();

        try {
            if (CommerceSettings::taxFlatRateBps($this->context) > 0) {
                return $this->chargesTax = true;
            }
            $container = $this->context->getContainer();
            if (!$container->has(TaxRateService::class)) {
                return $this->chargesTax = false;
            }
            $page = $container->get(TaxRateService::class)->list($this->context, null, null, 1, 1);

            return $this->chargesTax = ($page['total'] ?? 0) > 0;
        } catch (\Throwable) {
            return $this->chargesTax = false;
        }
    }

    /** The "incl. tax" note after a price: prices include tax in a store that charges it. */
    public function showsInclTaxNote(): bool
    {
        return $this->pricesIncludeTax() && $this->chargesTax();
    }

    /**
     * Records the workspace's price-display token on the render in progress — BEFORE the setting is
     * read, so a render that read the old mode carries the old token. An unreadable token leaves the
     * render uncacheable.
     */
    private function observePriceDisplayGuard(): void
    {
        if ($this->guardObserved) {
            return;
        }
        $this->guardObserved = true;

        $container = $this->context->getContainer();
        if (!$container->has(RenderContextExtension::class)) {
            return;
        }
        $extension = $container->get(RenderContextExtension::class);
        try {
            $tenant = $container->get(CommerceTenantResolution::class)->tenantUuid($this->context);
            $token = (new PriceDisplayGuard($container->get(CacheStore::class)))->read($tenant);
            $extension->observeGuard(PriceDisplayGuard::key($tenant), $token);
        } catch (\Throwable) {
            $extension->observeGuard(PriceDisplayGuard::key('unresolved'), null);
        }
    }
}
