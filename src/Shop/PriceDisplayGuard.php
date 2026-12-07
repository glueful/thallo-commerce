<?php

declare(strict_types=1);

namespace Thallo\Commerce\Shop;

use Glueful\Cache\CacheStore;
use Thallo\Commerce\Layouts\ShopLayoutTags;

/**
 * How a workspace's prices are shown (tax-inclusive prices design, "Cached pages"): a token replaced
 * whenever "Prices include tax" or the tax rate changes. Store-settings writes purge no pages, so every
 * render that prints a price reads this token before it reads the setting and keeps it as a cache
 * guard ({@see \Thallo\Render\Cache\RenderCacheGuards}): a cached page, its ETag, or a render that
 * read the old mode is never served once the token moves. Per workspace, so a switch in one keeps
 * every other workspace's cache.
 */
final class PriceDisplayGuard
{
    public const TTL = ShopLayoutTags::GENERATION_TTL;

    public function __construct(private readonly CacheStore $cache)
    {
    }

    public static function key(string $tenant): string
    {
        return 'thallo:commerce:price-display:' . $tenant;
    }

    /** The current token, created on first read; null when the cache cannot answer (never cached then). */
    public function read(string $tenant): ?string
    {
        $key = self::key($tenant);
        $token = $this->cache->get($key);
        if (ShopLayoutTags::isGeneration($token)) {
            return $token;
        }
        $this->cache->setNx($key, ShopLayoutTags::freshGeneration(), self::TTL);
        $token = $this->cache->get($key);
        return ShopLayoutTags::isGeneration($token) ? $token : null;
    }

    public function bump(string $tenant): void
    {
        $this->cache->set(self::key($tenant), ShopLayoutTags::freshGeneration(), self::TTL);
    }
}
