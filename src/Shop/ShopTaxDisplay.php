<?php

declare(strict_types=1);

namespace Thallo\Commerce\Shop;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Support\CommerceSettings;
use Glueful\Extensions\Commerce\Tax\TaxRateService;

/**
 * How the storefront talks about tax (tax-inclusive prices design): whether the workspace's prices
 * include tax (`commerce.tax.prices_include_tax`, the same setting Commerce prices by) and whether
 * the store charges tax at all, so a price never says "incl. tax" in a store that charges none.
 *
 * Read per request, inside the workspace being served. Never throws: a settings or tax-rate
 * read failure answers as Commerce's own defaults would (tax exclusive, no tax charged).
 */
final class ShopTaxDisplay
{
    private ?bool $chargesTax = null;

    public function __construct(private readonly ApplicationContext $context)
    {
    }

    public function pricesIncludeTax(): bool
    {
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
}
