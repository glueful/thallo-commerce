<?php

declare(strict_types=1);

namespace Thallo\Commerce\Shop;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Extensions\Commerce\Tenancy\CommerceTenantResolution;
use Glueful\Routing\RouteMiddleware;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Thallo\Commerce\Layouts\ShopLayoutTags;
use Thallo\Render\Http\Middleware\PreviewSessionMiddleware;
use Thallo\Render\Http\Middleware\RenderPageCache;
use Thallo\Render\Cache\RenderCacheGuards;
use Thallo\Render\Cache\RenderCacheHints;

use function config;

/**
 * Shop-specific catalog page cache (storefront-rendering spec §9) — the shop index, product
 * detail, and category archive routes. Deliberately SEPARATE from
 * {@see RenderPageCache} (path-only, strips queries, never carries a business tenant or a
 * `page` dimension): this cache's key is DIMENSION-COMPLETE —
 * `(tenant, resolvedLocale, activeTheme, appearanceFingerprint, path, page)` — so two tenants,
 * two locales, a theme switch, or an appearance change can never collide or serve stale
 * markup across each other. `page` is the ONLY allowlisted query parameter, bounded to a
 * canonical integer `1..1000`: an invalid/out-of-range value is a non-revealing 404 returned
 * BEFORE the downstream controller ever runs (never cached — this also protects against an
 * arbitrarily large `OFFSET` query), and ANY other query parameter present bypasses the cache
 * entirely (no read, no write) rather than risk keying on or ignoring untrusted input.
 *
 * Locale/theme/appearance come from the SAME trusted render services
 * {@see \Thallo\Commerce\Http\Shop\ShopCatalogController} and thallo-render's own
 * `RenderServiceProvider::makeRenderPageCache()` use — never from request/query input. The
 * appearance "fingerprint" is the resolved accent-neutral pair (there is no revision counter),
 * the exact same identity RenderPageCache keys on.
 *
 * Tags: `thallo:shop:catalog:{tenant}` (tenant-scoped catalog purges — the primary signal), the
 * global `thallo:shop:catalog` (theme/appearance purges, which carry no tenant identity), AND —
 * Commerce-Slice-2 Fix B — any surrogate tags {@see \Thallo\Commerce\Http\Shop\ShopCatalogController}
 * stamps on the response's `Cache-Tag` header (currently just `thallo:entry:{uuid}` for a
 * linked enrichment entry), read off the response and folded into this cache entry's own tags —
 * the EXACT mechanism {@see RenderPageCache} already uses for RenderController's `Cache-Tag`
 * header. Because `thallo:entry:{uuid}` is the SAME string the content engine's own cache-tag
 * invalidation listener already invalidates on an entry publish/update/delete (the identical
 * surrogate key {@see RenderPageCache}/the delivery API already tag every content response
 * with), a publish/edit/delete of the linked entry purges this cached product-detail page with
 * ZERO new purge/listener code in this pack — the header-to-tag fold below is the entire
 * mechanism. Storage/serve mechanics (ETag, 304, Cache-Control, 200/404/410/other eligibility)
 * mirror {@see RenderPageCache} exactly, through the SAME CacheStore binding this pack's purge
 * listeners invalidate.
 */
final class ShopPageCache implements RouteMiddleware
{
    private const TENANT_TAG_PREFIX = 'thallo:shop:catalog:';
    private const GLOBAL_TAG = 'thallo:shop:catalog';
    private const MIN_PAGE = 1;
    private const MAX_PAGE = 1000;

    public function __construct(
        private readonly CacheStore $cache,
        private readonly CommerceTenantResolution $tenants,
        /** The active theme's name, or what gives it when a worker's next job may have another. */
        private readonly string|\Closure $theme,
        /** Validated accent-neutral fingerprint (mirrors RenderPageCache's identity). */
        /** Evaluated per request: the key names the style class snapshot the request renders from. */
        private readonly \Closure $appearance,
        private readonly bool $enabled,
        private readonly int $ttl,
        private readonly ApplicationContext $context,
        private readonly ?\Thallo\Contracts\ThemeBlocks\BlockDefaults $blockDefaults = null,
    ) {
    }

    public function handle(Request $request, callable $next, ...$params): mixed
    {
        // Preview sessions bypass wholesale (mirrors RenderPageCache's identical check): no
        // read, no store. This layer only honors the attribute — it never parses cookies.
        if ($request->attributes->has(PreviewSessionMiddleware::ATTRIBUTE)) {
            return $next($request);
        }

        if (!$this->enabled) {
            return $next($request);
        }

        $page = $this->resolvePage($request);
        if ($page === null) {
            // A foreign query parameter is present — bypass entirely, untouched.
            return $next($request);
        }
        if ($page === false) {
            // `page` present but not a canonical integer in 1..1000 — non-revealing 404,
            // BEFORE the downstream controller runs. Never cached.
            return new Response('', 404, ['Cache-Control' => 'private, no-store']);
        }

        $tenant = $this->tenants->tenantUuid($this->context);
        $locale = (string) config($this->context, 'i18n.default_locale', 'en');
        // A layout surface's page (the route names its surface, type layouts plan C2) is keyed by the
        // workspace's layout generation for that surface, read HERE — before the controller reads the
        // layout. A change replaces the token after it commits, so a render that read the old layout
        // stores under a token no request reads again. No readable token: served, never cached.
        $surface = is_string($params[0] ?? null) && $params[0] !== '' ? $params[0] : null;
        $generation = null;
        if ($surface !== null) {
            $generation = $this->generation($surface, $tenant);
            if ($generation === null) {
                return $next($request);
            }
        }
        $key = $this->key($tenant, $locale, $request->getPathInfo(), $page, $surface, $generation);

        $hit = $this->cache->get($key);
        if (is_array($hit)) {
            // A guarded entry is served only while every guard still holds — checked before any
            // 304 decision, so a stale ETag is never confirmed (product grid spec §3.2).
            if (RenderCacheGuards::hold($this->cache, $hit['guards'] ?? [])) {
                return $this->respond($request, $hit);
            }
            $this->cache->delete($key);
        }

        // Tax-inclusive prices: shop pages print prices, so each is guarded by the workspace's price
        // display token, read HERE — before the controller reads the setting. A switch replaces the
        // token, so a render that read the old mode stores under a token no request accepts. No
        // readable token: served, never cached.
        $priceDisplay = (new PriceDisplayGuard($this->cache))->read($tenant);
        if ($priceDisplay === null) {
            return $next($request);
        }
        $priceDisplayKey = PriceDisplayGuard::key($tenant);

        $response = $next($request);
        if (!$response instanceof Response) {
            return $response;
        }

        $contentType = (string) $response->headers->get('Content-Type');
        if (!str_contains($contentType, 'text/html')) {
            return $response; // JSON 404s / redirects / non-HTML pass through untouched.
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getContent();
        $cacheTag = (string) $response->headers->get('Cache-Tag', '');

        if ($status === 200) {
            $hints = RenderCacheHints::fromRequest($request);
            // A block that read the price token itself and saw another value straddled a switch.
            $straddled = isset($hints->guards[$priceDisplayKey]) && $hints->guards[$priceDisplayKey] !== $priceDisplay;
            $guards = [$priceDisplayKey => $priceDisplay] + $hints->guards;
            $entry = $this->entry($body, 200, $contentType, $cacheTag, $guards);
            // Stored only while the render may be cached and every guard it read still holds.
            if (!$hints->uncacheable && !$straddled && RenderCacheGuards::hold($this->cache, $guards)) {
                $this->cache->set($key, $entry, $this->ttl);
                $this->cache->addTags(
                    $key,
                    [
                        ...$this->surrogateTags($cacheTag, $tenant),
                        ...$hints->storageTags,
                        self::TENANT_TAG_PREFIX . $tenant,
                        self::GLOBAL_TAG,
                    ],
                );
            }
            return $this->respond($request, $entry);
        }

        if ($status === 404 || $status === 410) {
            // A genuine content-driven 404/410 (unknown slug, tombstoned product) — uniform
            // validators only, never stored.
            return $this->respond($request, $this->entry($body, $status, $contentType, $cacheTag));
        }

        return $response; // 500s etc: never cached, untouched.
    }

    /**
     * The surrogate keys from a Cache-Tag header value (mirrors RenderPageCache). A layout surface's
     * tag names no workspace in the header, which reaches visitors; it is stored as the workspace's
     * own (type layouts plans C1, C2), so a layout change purges that workspace's pages only.
     *
     * @return list<string>
     */
    private function surrogateTags(string $cacheTag, string $tenant): array
    {
        if ($cacheTag === '') {
            return [];
        }
        $surfaces = [];
        foreach (ShopLayoutTags::SURFACES as $surface) {
            $surfaces[ShopLayoutTags::pageTag($surface)] = $surface;
        }
        return array_map(
            static fn (string $tag): string => isset($surfaces[$tag])
                ? ShopLayoutTags::tenantTag($surfaces[$tag], $tenant)
                : $tag,
            array_values(array_filter(array_map('trim', explode(',', $cacheTag)))),
        );
    }

    /**
     * Validates the query string against the `page` allowlist (spec §9).
     *
     * @return int|false|null the validated page (1..1000), `false` for an invalid/out-of-range
     *     `page` value (caller returns 404), or `null` when any OTHER query parameter is
     *     present (caller bypasses the cache).
     */
    private function resolvePage(Request $request): int|false|null
    {
        $params = $request->query->all();
        if ($params === []) {
            return self::MIN_PAGE;
        }
        if (array_keys($params) !== ['page']) {
            return null;
        }

        $raw = $params['page'];
        if (!is_string($raw) && !is_int($raw)) {
            return false;
        }
        $raw = (string) $raw;
        if (!preg_match('/^\d+$/', $raw)) {
            return false; // rejects non-integer, negative, decimal, and leading '+' forms.
        }

        $page = (int) $raw;
        if ($page < self::MIN_PAGE || $page > self::MAX_PAGE) {
            return false;
        }

        return $page;
    }

    /**
     * The workspace's layout generation for a surface: the stored token, or — when there is none
     * (never written, evicted, expired) — a fresh one created atomically. Whether this request's
     * `setNx` won or lost, the stored value is read back and used, so concurrent first requests agree
     * on one token and a token a change has just written is never overwritten. Null when no valid
     * token can be read back: the caller serves the page uncached.
     */
    private function generation(string $surface, string $tenant): ?string
    {
        $key = ShopLayoutTags::generationKey($surface, $tenant);
        $token = $this->cache->get($key);
        if (ShopLayoutTags::isGeneration($token)) {
            return $token;
        }
        $this->cache->setNx($key, ShopLayoutTags::freshGeneration(), ShopLayoutTags::GENERATION_TTL);
        $token = $this->cache->get($key);
        return ShopLayoutTags::isGeneration($token) ? $token : null;
    }

    /**
     * shop:{tenant}:{locale}:{theme}:{appearance}:{page}:[{surface}g{generation}:]{rawurlencode(normalizedPath)}
     * — the SAME rawurlencode discipline RenderPageCache documents (the Redis driver rejects
     * PSR-16-reserved characters in raw keys). A layout surface's page carries its generation.
     */
    private function key(
        string $tenant,
        string $locale,
        string $path,
        int $page,
        ?string $surface = null,
        ?string $generation = null,
    ): string {
        $theme = is_string($this->theme) ? $this->theme : ($this->theme)();
        $appearance = ($this->appearance)();
        $mark = $this->blockDefaults?->cacheMark() ?? '';
        if ($mark !== '') {
            $appearance .= '-d' . $mark;
        }
        $layout = $surface !== null && $generation !== null ? "{$surface}g{$generation}:" : '';
        return "shop:{$tenant}:{$locale}:{$theme}:{$appearance}:{$page}:{$layout}"
            . rawurlencode(RenderPageCache::normalizePath($path));
    }

    /**
     * @param array{body: string, status: int, contentType: string, cacheTag: string, etag: string,
     *     guards?: array<string,string>} $entry
     */
    private function respond(Request $request, array $entry): Response
    {
        $headers = [
            'Content-Type' => $entry['contentType'],
            'ETag' => $entry['etag'],
            'Cache-Control' => 'public, max-age=0, must-revalidate',
        ];
        if ($entry['cacheTag'] !== '') {
            $headers['Cache-Tag'] = $entry['cacheTag'];
        }
        if ($this->etagMatches($request, $entry['etag'])) {
            return new Response('', 304, $headers);
        }
        return new Response($entry['body'], $entry['status'], $headers);
    }

    /**
     * @param array<string,string> $guards the render's cache guards, stored with the entry
     * @return array{body: string, status: int, contentType: string, cacheTag: string, etag: string,
     *     guards: array<string,string>}
     */
    private function entry(string $body, int $status, string $contentType, string $cacheTag, array $guards = []): array
    {
        return [
            'body' => $body,
            'status' => $status,
            'contentType' => $contentType,
            'cacheTag' => $cacheTag,
            'etag' => '"' . sha1($body) . '"',
            'guards' => $guards,
        ];
    }

    private function etagMatches(Request $request, string $etag): bool
    {
        $ifNoneMatch = (string) $request->headers->get('If-None-Match', '');
        if ($ifNoneMatch === '') {
            return false;
        }
        foreach (array_map('trim', explode(',', $ifNoneMatch)) as $candidate) {
            if ($candidate === $etag || $candidate === 'W/' . $etag || $candidate === '*') {
                return true;
            }
        }
        return false;
    }
}
