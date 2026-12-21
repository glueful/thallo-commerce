<?php

declare(strict_types=1);

namespace Thallo\Commerce;

use Thallo\Contracts\ThemeBlocks\BlockDefaults;
use Thallo\Commerce\Http\Middleware\DiscountActorNamesMiddleware;
use Thallo\Commerce\Staff\ActorNameDirectory;
use Thallo\Commerce\Staff\UserActorNameDirectory;
use Thallo\Contracts\Capability\AvailabilityFingerprint;
use Glueful\Extensions\DeclaresLoadOrder;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Cache\CacheStore;
use Glueful\Container\RebindableContainer;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Database\Connection;
use Glueful\Encryption\EncryptionService;
use Glueful\Events\EventService;
use Glueful\Extensions\Commerce\Catalog\CatalogReader;
use Glueful\Extensions\Commerce\Catalog\SlugLifecycleAuthority;
use Glueful\Extensions\Audit\Contracts\AuditRecorderInterface;
use Glueful\Extensions\Commerce\Events\LatePaymentRejected;
use Glueful\Extensions\Commerce\Events\ProductDeleted;
use Glueful\Extensions\Commerce\Events\ProductSlugChanged;
use Glueful\Extensions\Commerce\Events\StorefrontCatalogChanged;
use Glueful\Extensions\Commerce\Contracts\OrderPaymentReturnUrlProvider;
use Glueful\Extensions\Commerce\Contracts\PaymentLinkPublicUrlProvider;
use Glueful\Extensions\Commerce\Contracts\PaymentLinkReturnUrlProvider;
use Glueful\Extensions\Commerce\Orders\CheckoutAttemptAuthority;
use Glueful\Extensions\Commerce\Orders\OrderFulfillmentService;
use Glueful\Extensions\Commerce\Orders\OrderPaymentService;
use Glueful\Extensions\Commerce\Orders\OrderRepository;
use Glueful\Extensions\Commerce\Tenancy\CommerceTenantPurge;
use Glueful\Extensions\Commerce\Tenancy\CommerceTenantResolution;
use Glueful\Extensions\Commerce\Support\CommerceSettingsOverride;
use Thallo\Commerce\Settings\SettingsStoreCommerceOverride;
use Thallo\Commerce\Authorization\ThalloCostAccessPolicy;
use Glueful\Extensions\Commerce\Contracts\CostAccessPolicy;
use Glueful\Extensions\Commerce\Tenancy\TenantAdopter;
use Glueful\Extensions\Contracts\Tenancy\TenantTableRegistry;
use Glueful\Extensions\ServiceProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Thallo\Commerce\Adoption\CommerceAdoptionContributor;
use Thallo\Commerce\Patterns\ShopLayoutPatternsContributor;
use Thallo\Commerce\Layouts\ProductSurface;
use Thallo\Commerce\Layouts\ShopIndexSurface;
use Thallo\Commerce\Layouts\ShopCategorySurface;
use Thallo\Commerce\Patterns\ShopPatternsContributor;
use Thallo\Commerce\Diagnostics\CommerceIntegrationDiagnostics;
use Thallo\Commerce\Email\CommerceEmailTemplates;
use Thallo\Commerce\Email\PaymentRequestMailer;
use Thallo\Commerce\Email\RichEmailAvailability;
use Thallo\Commerce\Email\SendOrderEmails;
use Thallo\Commerce\Events\ProductLinkChanged;
use Thallo\Commerce\Http\AdminCompleteSaleController;
use Thallo\Commerce\Http\AdminOrderExportController;
use Thallo\Commerce\Http\AdminOrderPaymentsController;
use Thallo\Commerce\Http\AdminOrderSearchController;
use Thallo\Commerce\Http\AdminPaymentLinkSendController;
use Thallo\Commerce\Http\CommerceMetaController;
use Thallo\Commerce\Http\CommerceSettingsController;
use Thallo\Commerce\Http\EmailSettingsController;
use Thallo\Commerce\Http\MarketplaceSettingsController;
use Thallo\Commerce\Http\ProductLinkController;
use Thallo\Commerce\Links\EntryLinkSearch;
use Thallo\Commerce\Links\LinkReconciler;
use Thallo\Commerce\Links\ProductLinkRepository;
use Thallo\Commerce\Links\ProductLinkService;
use Thallo\Commerce\Orders\AdminOrderSearchQuery;
use Thallo\Commerce\Orders\CompleteSaleCoordinator;
use Thallo\Commerce\Payments\OrderPaymentSummaryRepository;
use Thallo\Commerce\Payments\PaymentLinkDeliveryRepository;
use Thallo\Commerce\Http\Shop\CartCookie;
use Thallo\Commerce\Http\Shop\GuestOrderCookie;
use Thallo\Commerce\Http\Shop\ShopAssetController;
use Thallo\Commerce\Http\Shop\ShopBlockDataController;
use Thallo\Commerce\Http\Shop\ShopCartController;
use Thallo\Commerce\Http\Shop\ShopCatalogController;
use Thallo\Commerce\Http\Shop\ShopCheckoutController;
use Thallo\Commerce\Http\Shop\ShopCsrfGuard;
use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Glueful\Extensions\Payvia\Contracts\StrictPaymentEventListener;
use Glueful\Extensions\Payvia\Events\PaymentProviderEvent;
use Glueful\Extensions\Payvia\Repositories\PaymentIntentRepository;
use Glueful\Extensions\Payvia\Services\ConfirmationDispatcher;
use Thallo\Commerce\Payments\LatePaymentVisibilityListener;
use Thallo\Commerce\Payments\WebhookOrderSettlementListener;
use Thallo\Commerce\Payments\PaymentLinkReturnSigner;
use Thallo\Commerce\Payments\ThalloOrderPaymentReturnUrlProvider;
use Thallo\Commerce\Payments\ThalloPaymentLinkPublicUrlProvider;
use Thallo\Commerce\Payments\ThalloPaymentLinkReturnUrlProvider;
use Thallo\Commerce\Http\Shop\ShopPageRenderer;
use Thallo\Commerce\Http\Shop\ShopPaymentLinkController;
use Thallo\Commerce\Http\Shop\ShopPaymentLinkHeaders;
use Thallo\Commerce\Http\Shop\ShopProductCardAssembler;
use Thallo\Commerce\Http\Shop\ShopWishlistController;
use Thallo\Commerce\Listeners\EntryDeletedListener;
use Thallo\Commerce\Listeners\ProductDeletedListener;
use Thallo\Commerce\Purge\CommercePurgeHandler;
use Thallo\Commerce\Settings\InvoiceLogoResolver;
use Thallo\Commerce\Shop\Contribution\ShopReservedPathContributor;
use Thallo\Commerce\Shop\Contribution\ShopStylesheetContributor;
use Thallo\Commerce\Shop\Contribution\ShopTemplatePathContributor;
use Thallo\Commerce\Shop\ShopAssetMap;
use Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnAppearanceChange;
use Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnCatalogChange;
use Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnLinkChange;
use Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnMenuUpdate;
use Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnRegionUpdate;
use Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnSlugChange;
use Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnThemeChange;
use Thallo\Commerce\Shop\PackCheckoutAttemptAuthority;
use Thallo\Commerce\Shop\PackSlugLifecycleAuthority;
use Thallo\Commerce\Shop\ShopFrameEmbedding;
use Thallo\Commerce\Shop\ShopPageCache;
use Thallo\Commerce\Shop\ShopStorefrontLinkResolver;
use Thallo\Commerce\Shop\ShopUrlGenerator;
use Thallo\Commerce\Shop\ShopWishlistSurface;
use Thallo\Commerce\Shop\StorefrontPreviewUrlBuilder;
use Thallo\Commerce\Starter\ProductFieldBlocksContributor;
use Thallo\Commerce\Starter\ShopLayoutBlocksContributor;
use Thallo\Commerce\Starter\ProductStoryContributor;
use Thallo\Commerce\Starter\ShopBlockTypesContributor;
use Thallo\Commerce\Tenancy\ThalloCommerceTenantResolution;
use Thallo\Contracts\Capability\Capability;
use Thallo\Contracts\Capability\ManagementMode;
use Thallo\Contracts\Capability\ActivationCopy;
use Thallo\Contracts\Capability\DeclaresCapabilities;
use Thallo\Contracts\Capability\CapabilityRegistry;
use Thallo\Contracts\Content\RegionUpdated;
use Thallo\Contracts\Navigation\MenuUpdated;
use Thallo\Contracts\Delivery\CanonicalPublicOriginResolver;
use Thallo\Contracts\Delivery\StorefrontLinkResolver;
use Thallo\Contracts\Delivery\StorefrontWishlistResolver;
use Thallo\Contracts\Events\ContentLifecycleEvent;
use Thallo\Contracts\Settings\ThemeAppearanceChanged;
use Thallo\Contracts\Settings\ThemeChanged;
use Thallo\Contracts\Starter\StarterBlockTypeRegistry;
use Thallo\Contracts\Starter\StarterContributorRegistry;
use Thallo\Render\Contribution\RenderContributionRegistry;
use Thallo\Render\ThemeAppearanceSource;
use Thallo\Render\ThemeLocator;
use Thallo\Tenancy\Adoption\AdoptionContributorRegistry;
use Thallo\Contracts\Patterns\PatternContributorRegistry;
use Thallo\Tenancy\System\SystemFlags;

use function config;

final class CommerceIntegrationServiceProvider extends ServiceProvider implements
    DeclaresLoadOrder,
    DeclaresCapabilities
{
    /**
     * Source-verified edge (modules-not-extensions spec §5.2): this pack mounts commerce's
     * admin route catalog and binds its host seams — commerce's own routes and boot state
     * must exist first, preserving the pre-conversion route registration order.
     */
    public static function loadAfter(): array
    {
        return [\Glueful\Extensions\Commerce\CommerceServiceProvider::class];
    }

    /**
     * Post-extension tier (modules-not-extensions spec §5.2): app-integrated modules load
     * AFTER the extension universe, reproducing the pre-conversion order in which they lived
     * at the tail of config/extensions.php. Inter-module order comes from the
     * serviceproviders.php list (the orderer's stable tie-break).
     */
    public static function loadPriority(): int
    {
        return 100;
    }

    /** The table this pack owns for product-to-entry enrichment links (spec §5.1). */
    private const PRODUCT_LINK_TABLE = 'thallo_commerce_product_links';

    /**
     * The payment-link delivery ledger (payment-links spec §2.4). Registered as tenant-owned
     * alongside the link table and covered by this pack's purge handler + adoption contributor —
     * §2.4 names tenant purge/adoption as part of this table's contract, so it is not left to the
     * generic backstop.
     */
    private const PAYMENT_LINK_DELIVERY_TABLE = 'thallo_commerce_payment_link_deliveries';

    /**
     * Every table this pack owns and declares tenant-owned, in registration order. Cleanup-train
     * Task 10 added the last two: the storefront slug-history ledger and the checkout-attempt
     * idempotency ledger are both `(tenant_uuid, …)`-keyed pack tables, but neither was ever
     * registered here — so the tenancy backstop treated them as untenanted and the pack's own
     * purge handler / adoption contributor (which must claim exactly what is registered) left
     * their rows behind on a purge and their sentinel rows unadopted on enablement.
     *
     * @var list<string>
     */
    private const PACK_TENANT_TABLES = [
        self::PRODUCT_LINK_TABLE,
        self::PAYMENT_LINK_DELIVERY_TABLE,
        'thallo_commerce_product_slugs',
        'thallo_commerce_checkout_attempts',
    ];

    /**
     * Tenant resolution is infrastructure, not a user-facing surface: bound unconditionally
     * (never inside the capability gate in boot() below), so Commerce's own
     * `makeTenantResolver()` picks up the three-mode seam regardless of whether
     * `thallo.commerce` is enabled. Guarded by `interface_exists` (CommerceTenantResolution is
     * an interface, not a class -- `class_exists()` always returns false for it) so an install
     * where glueful/commerce isn't present stays inert instead of fatal-erroring on the
     * container compiling a reference to a missing type.
     *
     * @return array<string, mixed>
     */
    public static function services(): array
    {
        if (!interface_exists(CommerceTenantResolution::class)) {
            return [];
        }

        $services = [
            CommerceTenantResolution::class => [
                'factory' => [self::class, 'makeCommerceTenantResolution'],
                'shared' => true,
            ],
            // Store-settings spec §3.3: Commerce's runtime-settings seam, backed by thallo's own
            // `settings` table through the app's SettingsStore. The capability gate lives INSIDE
            // value() (compiled services can't bind conditionally) — disabled ⇒ pure config.
            CommerceSettingsOverride::class => [
                'factory' => [self::class, 'makeCommerceSettingsOverride'],
                'shared' => true,
            ],
            ProductLinkRepository::class => [
                'class'    => ProductLinkRepository::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ProductLinkService::class => [
                'class'    => ProductLinkService::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 7 (admin-commerce-area plan, slice 3): the linkage picker's tenant-scoped
            // entry search. Autowired -- Connection/CommerceTenantResolution/LocaleManagerInterface
            // are all plain container-bound services (i18n is a hard-dependency extension for this
            // pack's admin surface, unlike the soft-resolved seams elsewhere in this file).
            EntryLinkSearch::class => [
                'class'    => EntryLinkSearch::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ProductLinkController::class => [
                'class'    => ProductLinkController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 8 (admin-commerce-area plan, slice 3): the `/meta` settings/entitlement
            // probe. Autowired -- ApplicationContext/StorefrontPreviewUrlBuilder are plain
            // container-bound services; the neutral Thallo\Contracts\Authorization\
            // PermissionRequirementAuthority contract resolves to the SAME shared instance the
            // `content_permission` route middleware evaluates against (the engine app's own
            // provider aliases the contract to its concrete authority), so the endpoint's
            // can_view/can_manage flags and the route's own gate can never disagree.
            CommerceMetaController::class => [
                'class'    => CommerceMetaController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Manual draft discounts design §5: who gave each discount, named on the Commerce
            // admin mount. The alias sits on the concrete entry so the interface resolves to it.
            UserActorNameDirectory::class => [
                'class'    => UserActorNameDirectory::class,
                'shared'   => true,
                'autowire' => true,
                'alias'    => [ActorNameDirectory::class],
            ],
            DiscountActorNamesMiddleware::class => [
                'class'    => DiscountActorNamesMiddleware::class,
                'shared'   => true,
                'autowire' => true,
                'alias'    => [DiscountActorNamesMiddleware::ALIAS],
            ],
            // Cost access (cost, barcode and scanning design §4): Commerce enforces on every
            // admin route; Thallo answers from View costs / Edit costs. Only the concrete is
            // defined here: Commerce's own CostAccessPolicy default is written first and wins
            // the definition merge, so the contract id is re-pinned at boot()
            // ({@see self::rebindCostAccessPolicy()}).
            ThalloCostAccessPolicy::class => [
                'class'    => ThalloCostAccessPolicy::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 6 (orders-invoices-receipts plan): the one ownership+servability authority for
            // the invoice logo blob uuid. Autowired -- Connection is framework core; the
            // Glueful\Uploader\Contracts\BlobAccessPolicy and Thallo\Contracts\Delivery\
            // MediaUrlResolver seams are both bound UNCONDITIONALLY at the app level (never
            // behind this pack's own thallo.commerce gate), so this resolves regardless of
            // capability state -- CommerceSettingsController itself decides when to call it.
            InvoiceLogoResolver::class => [
                'class'    => InvoiceLogoResolver::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Store-settings spec §3.4: GET/PUT /settings. Autowired — storage resolves through
            // the pack-owned CommerceSettingsStore contract the host app binds.
            CommerceSettingsController::class => [
                'class'    => CommerceSettingsController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Payments settings RETIRED (platform-payments-settings spec, Task 6): moved to an
            // app-owned controller at `/v1/admin/settings/payments`. This pack no longer binds a
            // payments controller.
            // Spec §4.2 follow-up: GET/PUT /emails — the per-template order-email switches.
            EmailSettingsController::class => [
                'class'    => EmailSettingsController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Spec §3.6 Marketplace group: thin front over commerce's marketplace services.
            MarketplaceSettingsController::class => [
                'class'    => MarketplaceSettingsController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 3 (orders-invoices-receipts plan): TEMPORARY app-owned filtered orders search
            // (see AdminOrderSearchController's own docblock for the retirement condition).
            // AdminOrderSearchFilter is deliberately NOT bound here -- the controller constructs
            // it directly per-request from the live Request (`new AdminOrderSearchFilter($request)`,
            // mirroring every other request-driven QueryFilter in this codebase), so it carries
            // no DI entry of its own.
            AdminOrderSearchQuery::class => [
                'class'    => AdminOrderSearchQuery::class,
                'shared'   => true,
                'autowire' => true,
            ],
            AdminOrderSearchController::class => [
                'class'    => AdminOrderSearchController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 4 (orders-invoices-receipts plan): the bounded streamed CSV export sharing
            // AdminOrderSearchQuery/AdminOrderSearchFilter with the search controller above (see
            // AdminOrderExportController's own docblock). Same autowired-controller shape.
            AdminOrderExportController::class => [
                'class'    => AdminOrderExportController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 5 (orders-invoices-receipts plan): the admin order payment summary. Autowired
            // -- OrderPaymentSummaryRepository takes only Connection (see its own docblock for
            // why it never depends on any Payvia-provided service), so this is resolvable whether
            // or not glueful/payvia's own provider happens to be booted.
            OrderPaymentSummaryRepository::class => [
                'class'    => OrderPaymentSummaryRepository::class,
                'shared'   => true,
                'autowire' => true,
            ],
            AdminOrderPaymentsController::class => [
                'class'    => AdminOrderPaymentsController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 13 (admin-order-creation cycle 2, design spec §2.8): the complete-sale
            // orchestration. The coordinator takes an explicit factory rather than autowiring
            // because its last constructor parameter is an optional test-only `callable` seam
            // (see its own docblock) that has no container type to resolve -- production must
            // always get the no-op default, and a factory says so unambiguously. Its Commerce
            // collaborators (OrderRepository/OrderPaymentService/OrderFulfillmentService) resolve
            // lazily, exactly like AdminOrderPaymentsController's own autowired ones, so this
            // definition stays harmless when Commerce's provider is inactive and the (capability-
            // gated) route is unreachable anyway.
            CompleteSaleCoordinator::class => [
                'factory' => [self::class, 'makeCompleteSaleCoordinator'],
                'shared'  => true,
            ],
            AdminCompleteSaleController::class => [
                'class'    => AdminCompleteSaleController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            LinkReconciler::class => [
                'factory' => [self::class, 'makeLinkReconciler'],
                'shared'  => true,
            ],
            EntryDeletedListener::class => [
                'class'    => EntryDeletedListener::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ProductDeletedListener::class => [
                'class'    => ProductDeletedListener::class,
                'shared'   => true,
                'autowire' => true,
            ],
            CommerceIntegrationDiagnostics::class => [
                'factory' => [self::class, 'makeCommerceIntegrationDiagnostics'],
                'shared'  => true,
            ],
            // Task 10: the pack's PurgeHandler + AdoptionContributor (design spec §8). Both
            // factories soft-resolve their Commerce-side collaborator (CommerceTenantPurge /
            // TenantAdopter) via a container `has()` check rather than autowiring the type
            // directly -- autowiring would hard-fail when Commerce's own provider is inactive
            // (the service simply isn't bound then), where these handlers must instead degrade
            // per their own fail-closed/soft-skip rules. Mirrors `makeLinkReconciler`'s reasoning
            // above. The purge handler is also aliased so
            // `Thallo\Tenancy\TenancyServiceProvider::makePurgeResourceRegistry()` can pick it up
            // -- the exact mechanism `thallo.collections.purge_handler` already establishes.
            CommercePurgeHandler::class => [
                'factory' => [self::class, 'makeCommercePurgeHandler'],
                'shared'  => true,
                'alias'   => ['thallo.commerce.purge_handler'],
            ],
            CommerceAdoptionContributor::class => [
                'factory' => [self::class, 'makeCommerceAdoptionContributor'],
                'shared'  => true,
            ],
            // Payment links Task 12 (payment-links spec §2.4): the delivery-idempotency ledger,
            // the shared rich-email availability authority, the dedicated payment-request mailer,
            // and the pack's ONE payment-link route's controller.
            //
            // RichEmailAvailability gets an explicit factory rather than autowiring because its
            // ONE dependency is OPTIONAL by contract: an install whose framework notification
            // provider is inactive has no ChannelManager bound at all, and autowiring a nullable
            // constructor parameter is exactly the situation where "it happened to work" and
            // "it degrades correctly" are indistinguishable in a diff. Bound unconditionally —
            // CommerceMetaController's MANDATORY `email_available` flag must resolve on every
            // boot, including ones that can never send.
            RichEmailAvailability::class => [
                'factory' => [self::class, 'makeRichEmailAvailability'],
                'shared'  => true,
            ],
            PaymentLinkDeliveryRepository::class => [
                'class'    => PaymentLinkDeliveryRepository::class,
                'shared'   => true,
                'autowire' => true,
            ],
            PaymentRequestMailer::class => [
                'class'    => PaymentRequestMailer::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // An explicit factory, not autowiring: the controller's last two constructor
            // parameters are the LAZY PaymentLinkService/PaymentLinkPublicUrlProvider seams (see
            // its own docblock for why they must not be constructed on a request that refuses at
            // validation), so production must always receive the null defaults and a factory says
            // so unambiguously. Mirrors makeCompleteSaleCoordinator()'s identical reasoning.
            AdminPaymentLinkSendController::class => [
                'factory' => [self::class, 'makeAdminPaymentLinkSendController'],
                'shared'  => true,
            ],
            // Task 11 (storefront-rendering spec §5.2): the boot-built content-hash allowlist
            // ShopUrlGenerator::assets() and ShopAssetController both depend on. Built
            // unconditionally (like ShopUrlGenerator itself) — a cheap, side-effect-free
            // directory scan, harmless when thallo.commerce is disabled since nothing ever
            // reaches the (gated) asset route or a (gated) block template in that state.
            ShopAssetMap::class => [
                'factory' => [self::class, 'makeShopAssetMap'],
                'shared'  => true,
            ],
            // Task 7 (storefront-rendering spec §3): the single source of every shop/cart/
            // checkout URL. Eagerly resolved once from boot() (registerShopUrlContribution()
            // below), OUTSIDE the capability gate, so a misconfigured shop_prefix fails AT BOOT
            // rather than lazily on the first request.
            ShopUrlGenerator::class => [
                'factory' => [self::class, 'makeShopUrlGenerator'],
                'shared'  => true,
            ],
            // Task 5 (admin-commerce-area plan, slice 3): the sole absolute-storefront-URL
            // composer — origin (Task 6's CanonicalPublicOriginResolver, bound unconditionally at
            // the app level) + relative path (ShopUrlGenerator, immediately above). Bound
            // unconditionally alongside ShopUrlGenerator itself for the same reason: pure,
            // side-effect-free composition with no capability-gated behavior of its own.
            StorefrontPreviewUrlBuilder::class => [
                'factory' => [self::class, 'makeStorefrontPreviewUrlBuilder'],
                'shared'  => true,
            ],
            // Commerce-Slice-2 Fix A: the soft-bound seam thallo-render's RenderContextExtension
            // consumes (`shop_product_url()`/`shop_category_url()`/`shop_index_url()`) so a block
            // template's no-JS `<noscript>` fallback can link to the real catalog WITHOUT the
            // render pack ever importing ShopUrlGenerator. Bound unconditionally alongside
            // ShopUrlGenerator itself (not gated on thallo.commerce being enabled) — the render
            // pack's own soft-bind (`$container->has(StorefrontLinkResolver::class)`) is the
            // enablement gate, exactly like every other soft-bound RenderContextExtension seam.
            StorefrontLinkResolver::class => [
                'factory' => [self::class, 'makeStorefrontLinkResolver'],
                'shared'  => true,
            ],
            // Sections and templates design §6: names a Featured product's or Add to cart's product
            // on the stage (`shop_block_product_label()`), soft-bound by the render pack like the
            // link resolver above; it resolves the engine's services only when called.
            // Product grid spec §3.1: the grid's products for `product_grid()`, soft-bound by the
            // render pack like the block preview below.
            \Thallo\Contracts\Delivery\StorefrontProductGrid::class => [
                'class' => \Thallo\Commerce\Shop\ProductGrid::class,
                'shared'  => true,
                'autowire' => true,
            ],
            \Thallo\Contracts\Delivery\StorefrontBlockPreview::class => [
                'class' => \Thallo\Commerce\Shop\ShopBlockPreview::class,
                'shared'  => true,
                'autowire' => true,
            ],
            // Storefront-v1 Task 4 (spec §5): the wishlist seam thallo-render's
            // RenderContextExtension consumes (`shop_wishlist_scope()`/`shop_wishlist_url()`).
            // Bound unconditionally like StorefrontLinkResolver immediately above — compiled
            // services can't be capability-conditional — but UNLIKE that pure adapter, the
            // implementation itself re-checks `thallo.commerce` on every call and answers null
            // while it's off (the SettingsStoreCommerceOverride gate-at-use-time posture).
            StorefrontWishlistResolver::class => [
                'factory' => [self::class, 'makeStorefrontWishlistResolver'],
                'shared'  => true,
            ],
            // Storefront-v1 Task 7: the shared shop-page render seam (ShopCatalogController's
            // old private render(), extracted verbatim) and the shared batched card pipeline
            // (its old buildGrid() body) — both consumed by ShopCatalogController AND
            // ShopWishlistController so pages and cards can never drift between the two.
            ShopPageRenderer::class => [
                'class'    => ShopPageRenderer::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ShopProductCardAssembler::class => [
                'class'    => ShopProductCardAssembler::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // What a product's page renders from — the storefront's product route and the product
            // layout's stage (type layouts plan C1).
            \Thallo\Commerce\Shop\ShopProductPage::class => [
                'class'    => \Thallo\Commerce\Shop\ShopProductPage::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // What the shop home and a category page render from — the catalog routes and the shop
            // layouts' stage (type layouts plan C2).
            \Thallo\Commerce\Shop\ShopCatalogPage::class => [
                'class'    => \Thallo\Commerce\Shop\ShopCatalogPage::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Commerce\Layouts\ProductSurface::class => [
                'class'    => \Thallo\Commerce\Layouts\ProductSurface::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Commerce\Layouts\ShopIndexSurface::class => [
                'class'    => \Thallo\Commerce\Layouts\ShopIndexSurface::class,
                'shared'   => true,
                'autowire' => true,
            ],
            \Thallo\Commerce\Layouts\ShopCategorySurface::class => [
                'class'    => \Thallo\Commerce\Layouts\ShopCategorySurface::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ShopCatalogController::class => [
                'class'    => ShopCatalogController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Storefront-v1 Task 7: the wishlist page shell + bounded resolution endpoint.
            ShopWishlistController::class => [
                'class'    => ShopWishlistController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 11: the read-only JSON data source the 3 catalog-data block templates
            // hydrate from client-side, plus the fingerprinted static-asset controller.
            ShopBlockDataController::class => [
                'class'    => ShopBlockDataController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ShopAssetController::class => [
                'class'    => ShopAssetController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 9 (storefront-rendering spec §6): cart token custody + the `/_shop/cart/*`
            // CSRF guard + the cart endpoints/page controller. `CartCookie` has no dependencies
            // of its own; `ShopCartController` is autowired like `ShopCatalogController` above
            // (same TwigFactory/RenderContextExtension render seam, plus CartService/CartCookie/
            // ShopUrlGenerator/the origin resolver). `ShopCsrfGuard` gets an explicit factory —
            // unlike autowiring elsewhere in this file, this makes the Task-6
            // `CanonicalPublicOriginResolver` dependency it enforces origin checks against
            // impossible to miss in a diff.
            CartCookie::class => [
                'class'    => CartCookie::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ShopCsrfGuard::class => [
                'factory' => [self::class, 'makeShopCsrfGuard'],
                'shared'  => true,
            ],
            // Checkout-ui plan Task 3: hosted payments' browser return/cancel URLs. Commerce
            // soft-resolves this contract; binding it here makes the trusted-origin composition
            // (CanonicalPublicOriginResolver + ShopUrlGenerator — never the request Host) the one
            // authority for every placement/replay/retry initiation.
            OrderPaymentReturnUrlProvider::class => [
                'class'    => ThalloOrderPaymentReturnUrlProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Payment links Task 11 (payment-links spec §2.3): the public landing/initiate/receipt
            // surface. The signer is dependency-free (it derives app.key per call, never latches
            // a key); the controller autowires over Commerce's own PaymentLinkService binding and
            // this pack's ShopPageRenderer/ShopUrlGenerator.
            PaymentLinkReturnSigner::class => [
                'class'  => PaymentLinkReturnSigner::class,
                'shared' => true,
            ],
            // The two engine seams themselves are bound by CONCRETE class here and re-pinned onto
            // Commerce's contract ids at boot() — see rebindPaymentLinkSeams() for why the
            // contract ids cannot be won from this array.
            ThalloPaymentLinkPublicUrlProvider::class => [
                'class'    => ThalloPaymentLinkPublicUrlProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ThalloPaymentLinkReturnUrlProvider::class => [
                'class'    => ThalloPaymentLinkReturnUrlProvider::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ShopPaymentLinkHeaders::class => [
                'class'  => ShopPaymentLinkHeaders::class,
                'shared' => true,
            ],
            ShopPaymentLinkController::class => [
                'class'    => ShopPaymentLinkController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ShopCartController::class => [
                'class'    => ShopCartController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // The cart as the shop shows it: lines the engine now refuses (an archived product's,
            // since glueful/commerce 1.17.1) removed rather than failing the whole page.
            \Thallo\Commerce\Shop\AvailableCartView::class => [
                'class'    => \Thallo\Commerce\Shop\AvailableCartView::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // Task 8 (storefront-rendering spec §4): the pack's transactional slug-reservation
            // authority, bound to Commerce's own SlugLifecycleAuthority seam OUTSIDE the
            // thallo.commerce capability gate (registerShopCachePurgeListeners() below is the
            // analogous boot()-side infrastructure; this is the compile-time equivalent) — slug
            // integrity must hold even while the storefront capability itself is disabled.
            // Aliased (not separately bound) so Commerce's write path and the controller's
            // read-only ledger lookup (the old-slug 301) both resolve the SAME shared instance.
            PackSlugLifecycleAuthority::class => self::packSlugLifecycleAuthorityDefinition(),
            // Task 8 (storefront-rendering spec §9): the shop catalog page cache middleware
            // (index/product/category routes).
            ShopPageCache::class => [
                'factory' => [self::class, 'makeShopPageCache'],
                'shared'  => true,
            ],
            ShopFrameEmbedding::class => [
                'factory' => [self::class, 'makeShopFrameEmbedding'],
                'shared'  => true,
            ],
            PurgeShopCacheOnCatalogChange::class => [
                'factory' => [self::class, 'makePurgeShopCacheOnCatalogChange'],
                'shared'  => true,
            ],
            PurgeShopCacheOnSlugChange::class => [
                'factory' => [self::class, 'makePurgeShopCacheOnSlugChange'],
                'shared'  => true,
            ],
            PurgeShopCacheOnLinkChange::class => [
                'factory' => [self::class, 'makePurgeShopCacheOnLinkChange'],
                'shared'  => true,
            ],
            PurgeShopCacheOnRegionUpdate::class => [
                'factory' => [self::class, 'makePurgeShopCacheOnRegionUpdate'],
                'shared'  => true,
            ],
            PurgeShopCacheOnMenuUpdate::class => [
                'factory' => [self::class, 'makePurgeShopCacheOnMenuUpdate'],
                'shared'  => true,
            ],
            PurgeShopCacheOnThemeChange::class => [
                'factory' => [self::class, 'makePurgeShopCacheOnThemeChange'],
                'shared'  => true,
            ],
            PurgeShopCacheOnAppearanceChange::class => [
                'factory' => [self::class, 'makePurgeShopCacheOnAppearanceChange'],
                'shared'  => true,
            ],
            // Task 10 (storefront-rendering spec §7): the pack's durable checkout-attempt
            // authority, bound to Commerce's own CheckoutAttemptAuthority seam OUTSIDE the
            // thallo.commerce capability gate — the SAME "compile-time equivalent of
            // registerShopUrlContribution()" reasoning PackSlugLifecycleAuthority's own binding
            // comment gives above: the durable-idempotency guarantee must hold even while the
            // storefront capability itself is disabled (e.g. mid-incident), and Commerce
            // soft-resolves this seam once at ITS OWN boot regardless of this pack's gate.
            PackCheckoutAttemptAuthority::class => self::packCheckoutAttemptAuthorityDefinition(),
            // Task 10: guest order-credential cookie custody + the checkout controller. Both
            // autowired like CartCookie/ShopCartController above — GuestOrderCookie's only
            // dependency is EncryptionService (framework core, always resolvable via
            // ApplicationContext alone); ShopCheckoutController pulls CartService/CartCookie/
            // GuestOrderCookie/CheckoutService/CheckoutPresentation/CommerceTenantResolution/
            // OrderRepository/ShopUrlGenerator plus the same TwigFactory/RenderContextExtension
            // render seam ShopCatalogController/ShopCartController already use.
            GuestOrderCookie::class => [
                'class'    => GuestOrderCookie::class,
                'shared'   => true,
                'autowire' => true,
            ],
            ShopCheckoutController::class => [
                'class'    => ShopCheckoutController::class,
                'shared'   => true,
                'autowire' => true,
            ],
            // ReconcileLinksCommand / CommerceDiagnoseCommand are NOT registered here: they take
            // no constructor dependencies (getService() resolves LinkReconciler/
            // CommerceIntegrationDiagnostics lazily inside execute()) and are picked up by
            // discoverCommands() in boot() below, matching the thallo-tenancy pack's convention.
        ];

        // NOTE: Commerce's two PAYMENT-LINK host seams (PaymentLinkPublicUrlProvider /
        // PaymentLinkReturnUrlProvider) are deliberately NOT bound in this array. Commerce binds
        // its own "Unavailable" defaults for both ids, and
        // ContainerFactory::loadExtensionDefinitions() merges provider definitions id-by-id with
        // `$defs += $compiled` in resolver order — first writer wins — while this pack declares
        // loadAfter(CommerceServiceProvider). A definition here would therefore be silently
        // DROPPED, not applied. The seams are re-pinned at boot() instead
        // ({@see self::rebindPaymentLinkSeams()}), the same idiom
        // Thallo\Subscriptions\EnginePreemptionServiceProvider uses for the identical situation.

        // NOTE: Payvia's runtime-settings seam is deliberately NOT bound here any more.
        // Platform-payments-settings spec §2 (Task 4) moved gateway-credential ownership to the
        // HOST APP, which binds that seam from its own provider's services(): credentials are
        // installation-level infrastructure that webhook signature verification reads before any
        // tenant context exists, so they must not sit behind this pack's `thallo.commerce`
        // capability gate.

        // The webhook -> order settlement lane (payment-links final review). Registered LAST and
        // conditionally, because it is the one definition in this array that names a payvia type.
        $services += self::webhookOrderSettlementDefinitions();

        return $services;
    }

    /**
     * The strict-lane listener that turns a provider-verified `payment.succeeded` webhook into a
     * paid order ({@see WebhookOrderSettlementListener} for the whole rationale).
     *
     * `interface_exists()` because payvia is a SOFT dependency of this pack (it is not in the
     * package's composer requires; the app pulls it in). An install without payvia — or pinned to
     * a payvia older than the strict lane — registers nothing at all rather than compiling a
     * reference to a missing type.
     *
     * The `'tags'` key on the definition is what actually wires the tag: this is a `services()`
     * (DSL) provider, and `ContainerFactory` only consults a provider's static `tags()` for
     * typed `defs()`-based providers. A static `tags()` here would be dead code — the same trap
     * `SubscriptionsServiceProvider` documents at length for its own strict-lane bridge.
     *
     * @return array<string, mixed>
     */
    private static function webhookOrderSettlementDefinitions(): array
    {
        if (!interface_exists(StrictPaymentEventListener::class)) {
            return [];
        }

        return [
            WebhookOrderSettlementListener::class => [
                'factory' => [self::class, 'makeWebhookOrderSettlementListener'],
                'shared'  => true,
                'tags'    => [StrictPaymentEventListener::CONTAINER_TAG],
            ],
        ];
    }

    /**
     * Explicit factory rather than autowiring: the tenant runner is an OPTIONAL contract (a
     * single-store install binds none) and autowiring a nullable interface parameter is not a
     * thing the container does. Everything else is a plain payvia-bound service.
     */
    public static function makeWebhookOrderSettlementListener(
        ContainerInterface $container
    ): WebhookOrderSettlementListener {
        return new WebhookOrderSettlementListener(
            $container->get(ApplicationContext::class),
            $container->get(PaymentIntentRepository::class),
            $container->get(ConfirmationDispatcher::class),
            interface_exists(TenantContextRunner::class) && $container->has(TenantContextRunner::class)
                ? $container->get(TenantContextRunner::class)
                : null,
        );
    }

    public static function makeCommerceTenantResolution(ContainerInterface $container): CommerceTenantResolution
    {
        return new ThalloCommerceTenantResolution($container->get(SystemFlags::class), $container);
    }

    /**
     * Reads + normalizes `thallo-commerce.shop_prefix` (default 'shop') and constructs the
     * generator — {@see ShopUrlGenerator::normalizePrefix()} throws a loud \RuntimeException for
     * an empty or multi-segment prefix. Lazy by container convention, but
     * {@see self::registerShopUrlContribution()} resolves this EAGERLY during boot() so a bad
     * config value surfaces as a boot failure, not a first-request 500.
     */
    public static function makeShopUrlGenerator(ContainerInterface $container): ShopUrlGenerator
    {
        $context = $container->get(ApplicationContext::class);

        return new ShopUrlGenerator(
            (string) config($context, 'thallo-commerce.shop_prefix', 'shop'),
            $container->get(ShopAssetMap::class),
        );
    }

    /**
     * Payment links Task 12: the shared rich-email availability authority. Soft-resolves the
     * framework {@see \Glueful\Notifications\Services\ChannelManager} (a `has()` check, not a
     * `class_exists()` one — the class always autoloads with the framework; what varies is
     * whether the notifications provider bound it), so an install with no notification stack
     * answers `email_available=false` instead of failing to boot.
     */
    public static function makeRichEmailAvailability(ContainerInterface $container): RichEmailAvailability
    {
        return new RichEmailAvailability(
            $container->has(\Glueful\Notifications\Services\ChannelManager::class)
                ? $container->get(\Glueful\Notifications\Services\ChannelManager::class)
                : null,
        );
    }

    /**
     * Payment links Task 12: the send controller with its two LAZY engine seams left null (see
     * the class's own docblock). Its six eager collaborators are all plain container-bound
     * services; {@see PaymentLinkService} and {@see PaymentLinkPublicUrlProvider} are resolved
     * per-request from inside the controller, long after boot — which also means this definition
     * stays harmless when Commerce's provider is inactive and the (capability-gated) route is
     * unreachable anyway.
     */
    public static function makeAdminPaymentLinkSendController(
        ContainerInterface $container,
    ): AdminPaymentLinkSendController {
        return new AdminPaymentLinkSendController(
            $container->get(ApplicationContext::class),
            $container->get(OrderRepository::class),
            $container->get(CommerceTenantResolution::class),
            $container->get(PaymentLinkDeliveryRepository::class),
            $container->get(PaymentRequestMailer::class),
            $container->get(RichEmailAvailability::class),
        );
    }

    /** Task 11: scans the pack's own `assets/` directory — never request input. */
    public static function makeShopAssetMap(ContainerInterface $container): ShopAssetMap
    {
        return new ShopAssetMap(dirname(__DIR__) . '/assets');
    }

    /**
     * Task 5 (admin-commerce-area plan, slice 3): injects the Task-6
     * {@see CanonicalPublicOriginResolver} contract directly — the SAME app-level binding
     * {@see self::makeShopCsrfGuard()} already sources its origin authority from, so an admin
     * preview link and a CSRF-checked origin can never disagree about what "the canonical origin"
     * means.
     */
    public static function makeStorefrontPreviewUrlBuilder(
        ContainerInterface $container,
    ): StorefrontPreviewUrlBuilder {
        return new StorefrontPreviewUrlBuilder(
            $container->get(CanonicalPublicOriginResolver::class),
            $container->get(ShopUrlGenerator::class),
        );
    }

    /** Commerce-Slice-2 Fix A: a thin {@see ShopUrlGenerator} adapter — see the class docblock. */
    public static function makeStorefrontLinkResolver(ContainerInterface $container): ShopStorefrontLinkResolver
    {
        return new ShopStorefrontLinkResolver(
            $container->get(ShopUrlGenerator::class),
            static fn (): bool => $container->has(CapabilityRegistry::class)
                && $container->get(CapabilityRegistry::class)->isEnabled('thallo.commerce'),
        );
    }

    /**
     * Storefront-v1 Task 4 (spec §5): tenant resolution goes through the SAME shared
     * {@see CommerceTenantResolution} seam Commerce itself consumes (resolved live per call
     * inside the surface — see its docblock), and the capability closure re-reads
     * {@see CapabilityRegistry} on every invocation so a flip is honored immediately, with the
     * `has()` guard keeping pre-registry boots (CLI, partial harnesses) fail-closed to "off".
     */
    public static function makeStorefrontWishlistResolver(ContainerInterface $container): ShopWishlistSurface
    {
        return new ShopWishlistSurface(
            $container->get(ApplicationContext::class),
            $container->get(ShopUrlGenerator::class),
            $container->get(CommerceTenantResolution::class),
            static fn (): bool => $container->has(CapabilityRegistry::class)
                && $container->get(CapabilityRegistry::class)->isEnabled('thallo.commerce'),
        );
    }

    /**
     * Task 9 (storefront-rendering spec §6): injects the Task-6
     * {@see CanonicalPublicOriginResolver} contract directly — the engine app's own binding of
     * it (its ServiceProvider, outside this pack's namespace entirely) is the SAME single
     * authority the engine's own tenant-owned-blob public-URL provider delegates to for media
     * URLs, so storefront CSRF and media-URL generation can never disagree about what "the
     * canonical origin" means. Bound unconditionally at the app level (not behind this pack's
     * own Commerce guard), so no `has()` check is needed here.
     */
    public static function makeShopCsrfGuard(ContainerInterface $container): ShopCsrfGuard
    {
        return new ShopCsrfGuard(
            $container->get(ApplicationContext::class),
            $container->get(CanonicalPublicOriginResolver::class),
        );
    }

    /**
     * Payment links Task 11 (payment-links spec §2.3): re-pin Commerce's two payment-link host
     * seams onto this pack's implementations.
     *
     * WHY THIS IS NOT IN `services()`. Commerce binds BOTH ids itself — to its engine-owned
     * `UnavailablePaymentLink*Provider` defaults, so a generic host still compiles and receives a
     * typed unavailable outcome. `ContainerFactory::loadExtensionDefinitions()` then merges
     * provider definitions with `$defs += $compiled` in resolver order, which is FIRST-WRITER-WINS,
     * and this pack declares `loadAfter(CommerceServiceProvider)`. A `services()` entry for either
     * id would be silently discarded — the failure mode being a store that mints links nobody can
     * open, with nothing anywhere saying why. (An `alias` on the concrete definition loses for the
     * same reason: aliases are compiled into this provider's own map and merged identically.)
     *
     * Guarded three ways, all of which are real states rather than defensive noise:
     *  - before framework 1.82.1 a compiled container had no `load()`, so this would
     *    silently skip. Today container compilation always throws and falls back to the plain
     *    container; `tests/Integration/Subscriptions/SubjectResolverCompiledContainerGateTest.php`
     *    drives the real `ContainerFactory::create($context, prod: true)` path and turns red the
     *    day that stops being true, which is the same day this re-pin needs another home;
     *  - `interface_exists()` — an install pinned to a pre-payment-links Commerce must stay inert;
     *  - `has()` — if Commerce's provider is not active at all, the id is unbound and binding it
     *    would advertise an engine contract this boot cannot honour.
     *
     * The definitions are FACTORIES resolving this pack's own container-bound implementations, so
     * the engine's lazily-constructed `PaymentLinkService` (itself a factory) picks them up on
     * first resolution — which is always after boot.
     *
     * SINGLETON-LATCH FRAGILITY, stated because it is invisible otherwise: both seam ids are
     * SHARED, so anything that resolves `PaymentLinkService` (or either seam id directly) BEFORE
     * this method runs would latch Commerce's `Unavailable*` default for the rest of the process,
     * silently — a mint would then answer `public_url_unavailable` with nothing in any log saying
     * why. Nothing does today (the only consumers are this pack's own HTTP routes and Commerce's
     * admin routes, all of which resolve per-request, long after boot), and
     * `PaymentLinkHostSeamsTest` asserts both ids resolve to the Thallo implementations. A future
     * boot-time consumer of the payment-link service would have to load AFTER this provider.
     */
    /**
     * Commerce binds `CostAccessPolicy` to its allow-all default, and a pack definition for the
     * same id is dropped (first writer wins, this pack loads after Commerce). Re-pinned here, the
     * {@see self::rebindPaymentLinkSeams()} idiom, so Commerce's cost middleware asks Thallo's
     * View costs / Edit costs. Without a rebindable container the re-pin can't happen and Commerce's
     * allow-all default stays, so every admin user would see and set costs: that is logged as an
     * error on every boot rather than passing silently (CostAccessTest also fails).
     */
    private function rebindCostAccessPolicy(): void
    {
        if (!interface_exists(CostAccessPolicy::class)) {
            return;
        }
        if (!$this->app instanceof RebindableContainer) {
            error_log('[thallo-commerce] Cost permissions are NOT enforced: the container can\'t be rebound, '
                . 'so View costs / Edit costs fall back to Commerce\'s allow-all default.');
            return;
        }

        $this->app->load([
            CostAccessPolicy::class => new FactoryDefinition(
                CostAccessPolicy::class,
                static fn (ContainerInterface $c): ThalloCostAccessPolicy => $c->get(ThalloCostAccessPolicy::class),
            ),
        ]);
    }

    private function rebindPaymentLinkSeams(): void
    {
        // Interface guard (framework ≥ 1.82.1) so the re-pin also reaches the compiled container.
        if (!$this->app instanceof RebindableContainer) {
            return;
        }

        if (
            interface_exists(PaymentLinkPublicUrlProvider::class)
            && $this->app->has(PaymentLinkPublicUrlProvider::class)
        ) {
            $this->app->load([
                PaymentLinkPublicUrlProvider::class => new FactoryDefinition(
                    PaymentLinkPublicUrlProvider::class,
                    static fn (ContainerInterface $c): ThalloPaymentLinkPublicUrlProvider
                        => $c->get(ThalloPaymentLinkPublicUrlProvider::class),
                ),
            ]);
        }

        if (
            interface_exists(PaymentLinkReturnUrlProvider::class)
            && $this->app->has(PaymentLinkReturnUrlProvider::class)
        ) {
            $this->app->load([
                PaymentLinkReturnUrlProvider::class => new FactoryDefinition(
                    PaymentLinkReturnUrlProvider::class,
                    static fn (ContainerInterface $c): ThalloPaymentLinkReturnUrlProvider
                        => $c->get(ThalloPaymentLinkReturnUrlProvider::class),
                ),
            ]);
        }
    }

    /**
     * Task 8: `SlugLifecycleAuthority::class => ['alias' => X]` would NOT bind the interface —
     * {@see \Glueful\Container\Loader\DefaultServicesLoader::collectAliases()}'s alias direction
     * points AT the concrete entry, so the alias belongs on THIS (the concrete) definition,
     * guarded so an install missing Commerce's Catalog\SlugLifecycleAuthority interface (a
     * narrower check than the CommerceTenantResolution guard already wrapping the whole
     * services() array) never registers an alias to a non-existent type.
     *
     * @return array<string,mixed>
     */
    private static function packSlugLifecycleAuthorityDefinition(): array
    {
        $definition = [
            'factory' => [self::class, 'makePackSlugLifecycleAuthority'],
            'shared'  => true,
        ];
        if (interface_exists(SlugLifecycleAuthority::class)) {
            $definition['alias'] = [SlugLifecycleAuthority::class];
        }

        return $definition;
    }

    public static function makePackSlugLifecycleAuthority(ContainerInterface $container): PackSlugLifecycleAuthority
    {
        return new PackSlugLifecycleAuthority($container->get(Connection::class));
    }

    /**
     * Task 10: mirrors {@see self::packSlugLifecycleAuthorityDefinition()}'s identical
     * alias-on-the-concrete-definition reasoning — `CheckoutAttemptAuthority::class => ['alias'
     * => X]` would not actually bind the interface, so the alias is attached to THIS (the
     * concrete) definition instead, guarded so an install missing Commerce's
     * `Orders\CheckoutAttemptAuthority` interface never registers an alias to a non-existent
     * type.
     *
     * @return array<string,mixed>
     */
    private static function packCheckoutAttemptAuthorityDefinition(): array
    {
        $definition = [
            'factory' => [self::class, 'makePackCheckoutAttemptAuthority'],
            'shared'  => true,
        ];
        if (interface_exists(CheckoutAttemptAuthority::class)) {
            $definition['alias'] = [CheckoutAttemptAuthority::class];
        }

        return $definition;
    }

    public static function makePackCheckoutAttemptAuthority(
        ContainerInterface $container,
    ): PackCheckoutAttemptAuthority {
        return new PackCheckoutAttemptAuthority(
            $container->get(Connection::class),
            $container->get(EncryptionService::class),
        );
    }

    /**
     * Task 8 (storefront-rendering spec §9): mirrors thallo-render's own
     * `RenderServiceProvider::makeRenderPageCache()` sourcing exactly (the SAME CacheStore
     * binding, the SAME ThemeLocator/ThemeAppearanceSource identities) — the shop cache and the
     * render page cache must never disagree about what the "current" theme/appearance is.
     */
    /** Store-settings spec §3.3: storage flows through the pack-owned CommerceSettingsStore
     * contract, which the HOST app binds — this package never names an app class. */
    public static function makeCommerceSettingsOverride(ContainerInterface $container): CommerceSettingsOverride
    {
        return new SettingsStoreCommerceOverride();
    }

    public static function makeShopFrameEmbedding(ContainerInterface $container): ShopFrameEmbedding
    {
        $context = $container->get(ApplicationContext::class);

        return new ShopFrameEmbedding((string) config($context, 'render.admin_url', ''));
    }

    public static function makeShopPageCache(ContainerInterface $container): ShopPageCache
    {
        $context = $container->get(ApplicationContext::class);
        $appearance = $container->get(ThemeAppearanceSource::class);
        // Which features are on is part of a cached page's identity (search block spec §3.6).
        $availability = $container->has(AvailabilityFingerprint::class)
            ? $container->get(AvailabilityFingerprint::class)
            : null;

        return new ShopPageCache(
            $container->get(CacheStore::class),
            $container->get(CommerceTenantResolution::class),
            // Not before it is asked for: a cache is built before the request's workspace is known, and
            // loading the theme then would remember another workspace's settings.
            static fn (): string => $container->get(ThemeLocator::class)->activePaths()['name'],
            static fn (): string => $appearance->fingerprint()
                . ($availability !== null ? '-a' . $availability->current() : ''),
            (bool) config($context, 'thallo-commerce.shop_cache.enabled', true),
            (int) config($context, 'thallo-commerce.shop_cache.ttl', 3600),
            $context,
            $container->has(BlockDefaults::class) ? $container->get(BlockDefaults::class) : null,
        );
    }

    public static function makePurgeShopCacheOnCatalogChange(
        ContainerInterface $container,
    ): PurgeShopCacheOnCatalogChange {
        return new PurgeShopCacheOnCatalogChange($container);
    }

    public static function makePurgeShopCacheOnSlugChange(ContainerInterface $container): PurgeShopCacheOnSlugChange
    {
        return new PurgeShopCacheOnSlugChange($container);
    }

    public static function makePurgeShopCacheOnLinkChange(ContainerInterface $container): PurgeShopCacheOnLinkChange
    {
        return new PurgeShopCacheOnLinkChange($container);
    }

    public static function makePurgeShopCacheOnRegionUpdate(
        ContainerInterface $container,
    ): PurgeShopCacheOnRegionUpdate {
        return new PurgeShopCacheOnRegionUpdate($container);
    }

    public static function makePurgeShopCacheOnMenuUpdate(ContainerInterface $container): PurgeShopCacheOnMenuUpdate
    {
        return new PurgeShopCacheOnMenuUpdate($container);
    }

    public static function makePurgeShopCacheOnThemeChange(
        ContainerInterface $container,
    ): PurgeShopCacheOnThemeChange {
        return new PurgeShopCacheOnThemeChange($container);
    }

    public static function makePurgeShopCacheOnAppearanceChange(
        ContainerInterface $container,
    ): PurgeShopCacheOnAppearanceChange {
        return new PurgeShopCacheOnAppearanceChange($container);
    }

    /**
     * Deliberately NOT autowired: {@see LinkReconciler} takes the raw container (to lazily,
     * defensively resolve Commerce's CatalogReader/EntryExistenceReader only when actually
     * scanning -- see its own docblock for why a hard constructor dependency on them is unsafe).
     */
    public static function makeLinkReconciler(ContainerInterface $container): LinkReconciler
    {
        return new LinkReconciler(
            $container->get(ProductLinkRepository::class),
            $container,
            $container->get(SystemFlags::class),
            $container->has(EventService::class) ? $container->get(EventService::class) : null,
        );
    }

    /**
     * Task 13: {@see CompleteSaleCoordinator} with the production (absent) step-boundary probe.
     * The logger is soft-resolved the same way `makeSendOrderEmails()` does below, so a host
     * without a bound PSR logger still gets a working endpoint (it simply records nothing).
     */
    public static function makeCompleteSaleCoordinator(ContainerInterface $container): CompleteSaleCoordinator
    {
        return new CompleteSaleCoordinator(
            $container->get(ApplicationContext::class),
            $container->get(OrderRepository::class),
            $container->get(OrderPaymentService::class),
            $container->get(OrderFulfillmentService::class),
            $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null,
        );
    }

    public static function makeCommerceIntegrationDiagnostics(
        ContainerInterface $container,
    ): CommerceIntegrationDiagnostics {
        return new CommerceIntegrationDiagnostics(
            $container->get(ApplicationContext::class),
            $container->get(LinkReconciler::class),
        );
    }

    /**
     * Soft-resolves {@see CommerceTenantPurge} (see {@see CommercePurgeHandler}'s own docblock
     * for the fail-closed rule this feeds).
     */
    public static function makeCommercePurgeHandler(ContainerInterface $container): CommercePurgeHandler
    {
        return new CommercePurgeHandler(
            $container->get(Connection::class),
            $container->has(CommerceTenantPurge::class) ? $container->get(CommerceTenantPurge::class) : null,
        );
    }

    /**
     * {@see TenantAdopter} needs nothing of Commerce's provider, which may be inactive: the rows of a
     * store whose extension was switched off are adopted as well, or the store would come back empty.
     */
    public static function makeCommerceAdoptionContributor(
        ContainerInterface $container,
    ): CommerceAdoptionContributor {
        return new CommerceAdoptionContributor(
            $container->get(Connection::class),
            class_exists(TenantAdopter::class) ? new TenantAdopter() : null,
            $container->get(SystemFlags::class),
            $container->has(TenantAdopter::class),
        );
    }

    public function register(ApplicationContext $context): void
    {
        // Package configs are NOT auto-loaded — merge the pack's own tree under 'thallo-commerce'.
        $this->mergeConfig('thallo-commerce', require __DIR__ . '/../config/thallo-commerce.php');
    }

    public function capabilities(): array
    {
        return [
            new Capability(
                'thallo.commerce',
                label: 'Commerce',
                description: 'Adopts glueful/commerce and links Commerce products to Thallo entries.',
                owningPackage: 'glueful/commerce',
                management: ManagementMode::Activation,
                copy: new ActivationCopy(
                    turnOn: 'This prepares your store and adds products, orders, shop blocks and templates. '
                        . 'Your existing content is kept.',
                    turnOff: "Commerce's pages, blocks and menu are hidden. Products, orders and your content "
                        . 'are kept, and you can turn it on again.',
                    links: [
                        ['label' => 'Products', 'to' => '/commerce/products'],
                        ['label' => 'Block types', 'to' => '/settings/block-types'],
                    ],
                ),
            ),
        ];
    }

    public function boot(ApplicationContext $context): void
    {
        $registry = app($context, CapabilityRegistry::class);

        // Migrations register on INSTALL, not enable (outside the gate below), so disabling
        // the capability still preserves the link table.
        // Migrations are declared by the composer manifest (extra.glueful.migrations).

        // The pack owns thallo_commerce_product_links (design spec §8): register it directly
        // whenever TenantTableRegistry is bound — independent of the capability gate below, and
        // independent of Commerce's own table registration (Commerce registers its OWN tables
        // in its own boot(); this pack must not, and does not, register those again).
        $this->registerProductLinkTable($context);

        // Task 10: register this pack's AdoptionContributor with the shared
        // AdoptionContributorRegistry — a PUSH registration ("packs register in their
        // providers", design spec §8.1), outside the capability gate below for the same reason
        // as the purge handler (see registerAdoptionContributor()'s own docblock).
        $this->registerAdoptionContributor($context);

        // Cleanup listeners are maintenance infrastructure, not user-facing capability behavior
        // (design spec §6.2): registered OUTSIDE the gate below so disabling thallo.commerce can
        // never let previously-created links drift.
        $this->registerLifecycleListeners($context);

        // Task 7 (storefront-rendering spec §3/§5.1/§5.2): the shop prefix RESERVATION is
        // infrastructure, not user-facing behavior — OUTSIDE the gate below, exactly like the
        // purge handler/adoption contributor/lifecycle listeners above, so Render's catch-all
        // can never serve a builder page at the shop prefix path even while thallo.commerce
        // itself is disabled (see the method's own docblock). The pack TEMPLATE dir
        // contribution used to register here too but moved INSIDE the gate (capability-boundary
        // pin): the template paths are exactly what make stored shop blocks render their shells
        // + the shop.js script tag, and "capability off" means commerce absent from the
        // rendered page — stored blocks fall to blocks()' missing-template fallback while
        // disabled and return on re-enable with no migration or resync.
        $this->registerShopUrlContribution($context);

        // Task 8 (storefront-rendering spec §9): the shop cache purge listeners are the exact
        // same maintenance-infrastructure category as the lifecycle listeners above — outside
        // the capability gate below, so a slug/link/catalog mutation made just after disabling
        // thallo.commerce can never leave a stale entry for the NEXT time it's re-enabled.
        $this->registerShopCachePurgeListeners($context);

        // Money infrastructure, never behind the capability gate — a webhook for an order that
        // was placed while thallo.commerce was on must still settle.
        $this->registerWebhookOrderSettlement($context);

        // Same category, same reasoning: the settlement lane above is precisely what makes late
        // payments likelier, and a late payment that may need refunding must stay discoverable
        // whether or not the capability is currently on.
        $this->registerLatePaymentVisibility($context);

        // Gated by ENABLED state (spec §3) AND engine presence (distribution posture,
        // 2026-08-15): capabilities default ENABLED, and in a fresh install the engine is
        // tier-2 installed-but-disabled — so "capability on, engine absent" is the DEFAULT
        // state of a distributed Thallo, not an edge case. Registering the user-facing routes
        // there would violate the module's inertness contract: the controllers hard-depend on
        // engine services the container (correctly) never binds, turning every /commerce and
        // /checkout/pay request into a 500. The distribution smoke lane
        // (`composer test:distribution`) pins this. NOTE the probe is CONTAINER-based, not
        // `interface_exists()`: tier 2 means the engine's CODE ships (autoloadable — an
        // interface probe is always true) while its PROVIDER is disabled — only a container
        // binding proves the engine is actually active. Disabling thallo.commerce still
        // leaves migrations/tables/registration intact.
        // The starter shop block types are DECLARED regardless of the switch: every definition
        // carries `requiresCapability: thallo.commerce`, and the app applies the gate — seeding
        // them only while the capability is on (the first request after it turns on seeds them;
        // with workspaces on, `thallo:tenant:sync --all --kind=block_type`), and hiding their
        // rows from Settings › Block types (never deleting them) while it is off. Declaring
        // unconditionally is what lets the app know which rows are this pack's when the
        // capability is off. Registration itself never writes a row.
        $this->registerShopBlockTypeContributor($context);
        // Products as a search kind, registered whether or not Commerce is on, so the kind is
        // discoverable ("requires Commerce"); its engine services resolve only when used.
        $this->registerProductsSearchSource($context);

        $engineActive = $context->getContainer()->has(\Glueful\Extensions\Commerce\Catalog\CatalogService::class);
        if ($registry->isEnabled('thallo.commerce') && $engineActive) {
            $this->loadRoutesFrom(__DIR__ . '/../routes/admin-routes.php');
            $this->loadRoutesFrom(__DIR__ . '/../routes/shop-routes.php');

            // Payment links Task 11 (payment-links spec §2.3): re-pin Commerce's two payment-link
            // host seams onto this pack's implementations, INSIDE the gate — the seams and the
            // public routes they point at must appear and disappear together, or a minted link
            // would carry a URL that 404s.
            $this->rebindPaymentLinkSeams();
            $this->rebindCostAccessPolicy();

            // Capability-boundary pin: the pack template dir joins Render's resolution chain
            // ONLY while the capability is on. With it off, `blocks/product-grid.twig` etc.
            // simply don't exist in the Twig loader, so stored shop blocks render through the
            // normal missing-template fallback — no shop HTML, no shop.js script tag, no /cart
            // links — and reappear on the next enabled boot with no migration or resync
            // (registration is boot-time and data is never touched).
            $this->registerShopTemplatePaths($context);
            $this->registerFieldOptionSources($context);

            // Task 11: the starter "Product story" content-type contribution (design spec §9) is
            // user-facing batteries-included content, unlike the maintenance infrastructure
            // above -- it registers ONLY while the capability is on. Contributor discovery alone
            // never mutates existing tenants (it only makes the type PARTICIPATE in fresh
            // provisioning and normal syncs); adopting it into pre-existing tenants is the
            // explicit, retryable `php glueful thallo:tenant:sync --all --kind=content_type` step
            // documented in this pack's README, run once after enabling the capability.
            $this->registerStarterContributor($context);

            // Sections and templates design §6: the shop's sections and page templates join the page
            // library — user-facing batteries-included content, so ONLY while the capability is on.
            // Off, the palette offers none; pages keep the shop blocks they already hold.
            $this->registerPatternContributor($context);

            // Type layouts plan C1: the product page is a layout surface only while the capability
            // is on and the engine is bound — off, the Layouts page has no product row and no
            // product page renders; a saved product layout stays and returns on re-enable.
            $this->registerLayoutSurface($context);

            // Store-settings spec §4: transactional order emails are USER-FACING capability
            // behavior — definitions register into the email extension's registry (they then
            // appear, editable, in Settings › Email) and the listener sends through the
            // notification pipeline. Both are soft-gated on the email/notification services
            // actually being bound, so an install without glueful/email-notification boots clean.
            $this->registerOrderEmails($context);
        } else {
            $this->registerSwitchedOffShopTemplatePaths($context);
        }

        // The reconcile sweep + diagnostics commands are maintenance/read-only surfaces too, for
        // the identical reason as the listeners above — outside the capability gate. Discovered
        // (not eagerly resolved via services()+commands()) so `php glueful <anything>` is safe
        // even when Commerce's own provider is inactive — mirrors thallo-tenancy's own
        // discoverCommands() convention.
        $this->discoverCommands('Thallo\\Commerce\\Console', __DIR__ . '/Console');
    }

    /**
     * Design spec §6.2: cleanup listeners register OUTSIDE the `thallo.commerce` capability
     * gate, whenever their source provider is available.
     *
     *  - `entry.deleted` (via the neutral {@see ContentLifecycleEvent} contract — never the
     *    engine's concrete entry-deleted event class directly, packs may not reference the
     *    engine app's namespace) registers unconditionally, once this pack's own base services
     *    exist (guarded above by
     *    `interface_exists(CommerceTenantResolution::class)` in {@see services()}) —
     *    {@see EntryDeletedListener}'s own dependencies never touch a Commerce container
     *    binding, so it is safe to construct even when Commerce's provider is inactive.
     *  - Commerce's `ProductDeleted` registers ONLY when the event class exists (composer
     *    presence) AND Commerce's own provider is active (`CatalogReader` bound) — that event
     *    can only ever fire when Commerce is active in the first place.
     */
    /**
     * Store-settings spec §4.1/§4.2. Every guard is a SOFT dependency check: the email
     * extension's registry contract, Commerce's event classes, EventService, and
     * NotificationService must all be present — any absence means "no order emails", never a
     * boot failure. Registration is per-request-idempotent: DefinitionRegistry allows
     * re-registering a key under the SAME owner.
     */
    private function registerOrderEmails(ApplicationContext $context): void
    {
        if (
            !interface_exists(\Glueful\Extensions\Contracts\Email\EmailTemplateRegistry::class)
            || !class_exists(\Glueful\Extensions\Commerce\Events\OrderPlaced::class)
        ) {
            return;
        }
        $container = $context->getContainer();
        if (
            !$container->has(\Glueful\Extensions\Contracts\Email\EmailTemplateRegistry::class)
            || !$container->has(EventService::class)
            || !$container->has(\Glueful\Notifications\Services\NotificationService::class)
        ) {
            return;
        }

        $container->get(\Glueful\Extensions\Contracts\Email\EmailTemplateRegistry::class)
            ->register(...CommerceEmailTemplates::definitions());

        // ONE sender at a time: Commerce ships its OWN (dormant-by-default) order mailer —
        // OrderMailListener behind `commerce.email.enabled`. If an operator turned that on,
        // registering this listener too would DOUBLE-EMAIL every buyer, so Commerce's own
        // switch wins and thallo's registry-templated sender stands down (definitions still
        // register above — the templates stay visible/editable either way).
        if ((bool) config($context, 'commerce.email.enabled', false)) {
            return;
        }

        $listener = new SendOrderEmails(
            $context,
            $container->get(\Glueful\Notifications\Services\NotificationService::class),
            $container->has(\Psr\Log\LoggerInterface::class)
                ? $container->get(\Psr\Log\LoggerInterface::class)
                : null,
        );

        /** @var EventService $events */
        $events = $container->get(EventService::class);
        $events->addListener(\Glueful\Extensions\Commerce\Events\OrderPlaced::class, [$listener, 'onOrderPlaced']);
        $events->addListener(\Glueful\Extensions\Commerce\Events\OrderPaid::class, [$listener, 'onOrderPaid']);
        $events->addListener(
            \Glueful\Extensions\Commerce\Events\OrderFulfilled::class,
            [$listener, 'onOrderFulfilled']
        );
        $events->addListener(
            \Glueful\Extensions\Commerce\Events\OrderCanceled::class,
            [$listener, 'onOrderCanceled']
        );
    }

    private function registerLifecycleListeners(ApplicationContext $context): void
    {
        if (!interface_exists(CommerceTenantResolution::class)) {
            return; // Commerce package itself absent — none of this pack's services are bound.
        }
        $container = $context->getContainer();
        if (!$container->has(EventService::class)) {
            return;
        }
        /** @var EventService $events */
        $events = $container->get(EventService::class);

        $events->addListener(ContentLifecycleEvent::class, [
            app($context, EntryDeletedListener::class),
            'onContentChanged',
        ]);

        if (class_exists(ProductDeleted::class) && $container->has(CatalogReader::class)) {
            $events->addListener(ProductDeleted::class, app($context, ProductDeletedListener::class));
        }
    }

    /**
     * The webhook -> order settlement lane's STALE-COMPILED-CONTAINER guard.
     *
     * {@see self::webhookOrderSettlementDefinitions()} decides from a live probe at COMPILE time
     * (frozen into a compiled container) while this runs on every boot. A container compiled
     * before this listener existed leaves payvia's `composeStrictLane()` without it, and webhook
     * settlement is SILENTLY DEAD — the exact failure this whole lane exists to fix. The probe is
     * over the TAG'S CONTENTS, never over `has(id)`/`has(TAG)`; see
     * {@see self::strictLaneCarriesSettlementListener()} for why both of those are unreachable or
     * untrue in the realistic shapes. Degraded delivery beats none, so the listener is attached to the ordinary
     * `PaymentProviderEvent` bus instead, and the log says plainly what is degraded about it:
     * bus dispatch is fault-isolated, so a settlement that THROWS is caught and logged rather
     * than retried. The order simply stays `pending_payment` (recoverable through the
     * authenticated `POST /payvia/payments/confirm`); no money moves twice, because every CAS in
     * the chain is unchanged. The real fix is recompiling the container.
     */
    /**
     * Wire {@see LatePaymentVisibilityListener} onto the engine's `LatePaymentRejected`
     * (cleanup-train Task 10). Registered OUTSIDE the capability gate for the same reason as the
     * settlement listener above.
     *
     * The audit collaborator is soft-resolved in the stronger sense: `glueful/audit` is a
     * host-app EXTENSION, not a dependency of this pack, so `interface_exists` comes first (the
     * class may genuinely be absent) and the container check second (it may be present but its
     * provider inactive). With no audit backend there is no operator-visible surface to write to,
     * so nothing is registered at all — the engine's own `payment_late_rejected` order event is
     * unaffected and remains the authoritative record. The logger is soft-resolved the same way
     * `makeCompleteSaleCoordinator()` does above: a host without a bound PSR logger still gets a
     * working listener, it just logs nothing on a failure it swallows.
     */
    private function registerLatePaymentVisibility(ApplicationContext $context): void
    {
        if (
            !class_exists(LatePaymentRejected::class)
            || !interface_exists(AuditRecorderInterface::class)
            || !$context->hasContainer()
        ) {
            return;
        }

        $container = $context->getContainer();
        if (
            !$container->has(EventService::class)
            || !$container->has(AuditRecorderInterface::class)
        ) {
            return;
        }

        /** @var EventService $events */
        $events = $container->get(EventService::class);
        $events->addListener(LatePaymentRejected::class, [
            new LatePaymentVisibilityListener(
                $context,
                $container->get(AuditRecorderInterface::class),
                $container->has(LoggerInterface::class) ? $container->get(LoggerInterface::class) : null,
            ),
            'onLatePaymentRejected',
        ]);
    }

    private function registerWebhookOrderSettlement(ApplicationContext $context): void
    {
        if (
            !interface_exists(StrictPaymentEventListener::class)
            || !class_exists(PaymentProviderEvent::class)
            || !$context->hasContainer()
        ) {
            return;
        }

        $container = $context->getContainer();
        if (!$container->has(EventService::class)) {
            return;
        }

        // Payvia is a SOFT dependency (tier 2, off by default). Without its provider there is
        // no settlement lane to be dead — payments degrade to manual collection by design.
        if (!self::payviaIsActive($container)) {
            return;
        }

        if (self::strictLaneCarriesSettlementListener($container)) {
            return;
        }

        try {
            // NOT `$container->get(WebhookOrderSettlementListener::class)`: on the stale-container
            // shape the definition itself is what is missing, so the id is unbound. The public
            // factory is used directly instead — its three collaborators all come from payvia's
            // OWN definitions, which a container compiled while payvia was installed does have.
            $listener = $container->has(WebhookOrderSettlementListener::class)
                ? $container->get(WebhookOrderSettlementListener::class)
                : self::makeWebhookOrderSettlementListener($container);
        } catch (\Throwable $e) {
            error_log(
                '[Thallo\Commerce] CRITICAL: webhook order settlement is DEAD — the strict lane '
                . 'does not carry ' . WebhookOrderSettlementListener::class . ' and the degraded '
                . 'bus fallback could not be constructed either: ' . $e->getMessage()
                . '. Provider webhooks will NOT settle orders; every payment must be confirmed '
                . 'manually through POST /payvia/payments/confirm until the container is '
                . 'recompiled (di:container:compile --force).'
            );

            return;
        }

        error_log(
            '[Thallo\Commerce] CRITICAL: payvia is installed but the strict payment-event lane '
            . 'does not carry ' . WebhookOrderSettlementListener::class . ' — this looks like a '
            . 'stale compiled container built before this listener existed (the '
            . StrictPaymentEventListener::CONTAINER_TAG . ' tag may still be bound by ANOTHER '
            . 'contributor, which is why the tag being present proves nothing). Falling back to '
            . 'the DEGRADED event-bus lane so provider webhooks still settle orders. That lane is '
            . 'fault-isolated: a settlement failure is swallowed and logged, never retried, and '
            . 'the order stays pending_payment until someone confirms it manually. Recompile the '
            . 'container (di:container:compile --force) to restore the strict lane.'
        );

        /** @var EventService $events */
        $events = $container->get(EventService::class);
        $events->addListener(PaymentProviderEvent::class, [$listener, 'onProviderEvent']);
    }

    /**
     * Does the live strict lane ACTUALLY carry this pack's settlement listener?
     *
     * The obvious probes are both wrong, and each is wrong in a way that silently disables the
     * fallback in exactly the shape it was written for:
     *
     *  - `has(WebhookOrderSettlementListener::class) && !has(TAG)` can never be true. The
     *    definition and its tag are emitted by the SAME interface_exists-guarded block, and
     *    `ContainerFactory` binds a tagged-iterator entry for any tag with at least one
     *    contributor — so the two always appear and disappear together.
     *  - `has(TAG)` alone proves nothing about US: `SubscriptionsServiceProvider` tags its own
     *    strict-lane bridge under the same id, so a container compiled before THIS listener
     *    existed still answers `true` while carrying no settlement listener at all.
     *
     * Only the tag's CONTENTS answer the real question, which is what payvia's
     * `composeStrictLane()` will actually iterate. An unbound tag, a non-iterable value, or a
     * lane that simply does not include us all mean the same thing: settlement is not wired.
     */
    /** Payvia's provider is loaded iff its own services are bound (autoload alone proves nothing). */
    public static function payviaIsActive(ContainerInterface $container): bool
    {
        return class_exists(PaymentIntentRepository::class) && $container->has(PaymentIntentRepository::class);
    }

    private static function strictLaneCarriesSettlementListener(ContainerInterface $container): bool
    {
        if (!$container->has(StrictPaymentEventListener::CONTAINER_TAG)) {
            return false;
        }

        try {
            $tagged = $container->get(StrictPaymentEventListener::CONTAINER_TAG);
        } catch (\Throwable) {
            return false;
        }

        if (!is_iterable($tagged)) {
            return false;
        }

        foreach ($tagged as $listener) {
            if ($listener instanceof WebhookOrderSettlementListener) {
                return true;
            }
        }

        return false;
    }

    /**
     * Task 8 (storefront-rendering spec §9): the shop catalog cache's five purge listeners.
     * {@see StorefrontCatalogChanged} covers all 11 of its closed reasons through ONE
     * registration — the reason lives on the event INSTANCE, not the event class, so this
     * pack never needs (or could construct) a per-reason listener list.
     * {@see ProductSlugChanged}/{@see StorefrontCatalogChanged} are Commerce classes, guarded
     * by `class_exists()` (composer presence) exactly like {@see self::registerLifecycleListeners()}'s
     * `ProductDeleted` guard above; {@see ProductLinkChanged} is this pack's own class and
     * {@see ThemeChanged}/{@see ThemeAppearanceChanged} live in the hard-dependency
     * thallo-contracts package, so neither needs a class_exists() guard.
     */
    private function registerShopCachePurgeListeners(ApplicationContext $context): void
    {
        if (!interface_exists(CommerceTenantResolution::class)) {
            return; // Commerce package itself absent — none of this pack's services are bound.
        }
        $container = $context->getContainer();
        if (!$container->has(EventService::class)) {
            return;
        }
        /** @var EventService $events */
        $events = $container->get(EventService::class);

        if (class_exists(StorefrontCatalogChanged::class)) {
            $events->addListener(StorefrontCatalogChanged::class, [
                app($context, PurgeShopCacheOnCatalogChange::class),
                'onCatalogChanged',
            ]);
        }
        if (class_exists(StorefrontCatalogChanged::class)) {
            $events->addListener(StorefrontCatalogChanged::class, [
                new \Thallo\Commerce\Search\PushCatalogChangesToSearch(
                    static fn (): \Thallo\Contracts\Search\SearchIndex => self::searchIndex($container),
                ),
                'onCatalogChanged',
            ]);
        }
        if (class_exists(ProductSlugChanged::class)) {
            $events->addListener(ProductSlugChanged::class, [
                app($context, PurgeShopCacheOnSlugChange::class),
                'onSlugChanged',
            ]);
        }
        $events->addListener(ProductLinkChanged::class, [
            app($context, PurgeShopCacheOnLinkChange::class),
            'onLinkChanged',
        ]);
        // Header/footer chrome renders on shop pages too, but those live in the SHOP cache —
        // without this the render-cache purge alone left stale chrome on /shop & friends.
        $events->addListener(RegionUpdated::class, [
            app($context, PurgeShopCacheOnRegionUpdate::class),
            'onRegionUpdated',
        ]);
        // A menu renders in that chrome: a menu edit must reach the shop's pages likewise.
        $events->addListener(MenuUpdated::class, [
            app($context, PurgeShopCacheOnMenuUpdate::class),
            'onMenuUpdated',
        ]);
        $events->addListener(ThemeChanged::class, [
            app($context, PurgeShopCacheOnThemeChange::class),
            'onThemeChanged',
        ]);
        $events->addListener(ThemeAppearanceChanged::class, [
            app($context, PurgeShopCacheOnAppearanceChange::class),
            'onAppearanceChanged',
        ]);
        // Type layouts plan C1: a product layout change purges that workspace's product pages.
        $events->addListener(\Thallo\Contracts\Layouts\LayoutChanged::class, [
            new \Thallo\Commerce\Shop\Listeners\PurgeShopCacheOnLayoutChange($container),
            'onLayoutChanged',
        ]);
    }

    /**
     * Register every pack-owned tenant table ({@see self::PACK_TENANT_TABLES}) into
     * the tenancy backstop — but only when
     * TenantTableRegistry is bound (the glueful/tenancy extension is active). Unlike
     * {@see \Thallo\Tenancy\TenancyServiceProvider::registerTenantTables()}, this does NOT also
     * gate on tenancy-enforcement flags: the pack's own table is always declared tenant-owned
     * once the registry exists, matching design spec §8 ("whenever TenantTableRegistry is
     * bound, its provider registers that table exactly once").
     *
     * register() is documented as idempotent (re-registering a table is a no-op), so calling
     * this on every boot() is safe even if boot() runs more than once in a process — "exactly
     * once" is a property of any conformant registry, not of extra state kept here.
     *
     * The registry is an injectable seam (defaults to a container lookup) so this is
     * unit-testable without a full tenancy-enabled boot.
     */
    public function registerProductLinkTable(
        ApplicationContext $context,
        ?TenantTableRegistry $registry = null,
    ): bool {
        if ($registry === null) {
            $container = $context->getContainer();
            if (!$container->has(TenantTableRegistry::class)) {
                return false;
            }
            /** @var TenantTableRegistry $registry */
            $registry = $container->get(TenantTableRegistry::class);
        }

        $registry->register(self::PACK_TENANT_TABLES);

        return true;
    }

    /**
     * Push {@see CommerceAdoptionContributor} into the shared {@see AdoptionContributorRegistry}
     * — unlike `PurgeResourceRegistry` (a factory-built registry that pulls sibling handlers via
     * an aliased container lookup, see `Thallo\Tenancy\TenancyServiceProvider::
     * makePurgeResourceRegistry()`), `AdoptionContributorRegistry` is bound as a plain shared
     * instance with NO aggregating factory — its own binding docblock in
     * `Thallo\Tenancy\TenancyServiceProvider::services()` and design spec §8.1 both describe
     * "packs register in their providers" as the intended mechanism, so this pack's provider
     * calls `register()` directly here, exactly like the well-established
     * `CapabilityRegistry::register(new Capability(...))` idiom used throughout every pack.
     *
     * Outside the `thallo.commerce` capability gate (design spec §8.1: adoption is enablement-time
     * infrastructure, not user-facing behavior — a workspace enabling tenancy must adopt this
     * pack's data regardless of whether the capability happens to be on or off at that moment,
     * exactly like the purge handler and lifecycle listeners above).
     *
     * `AdoptionContributorRegistry::register()` throws on a duplicate id (unlike
     * `TenantTableRegistry::register()`'s idempotent "set" semantics), so this method guards
     * against a re-registration explicitly rather than relying on the registry to no-op it —
     * safe even if `boot()` were ever invoked twice against the same container/registry instance.
     *
     * The registry is an injectable seam (defaults to a container lookup) so this is
     * unit-testable without a full tenancy-enabled boot, mirroring registerProductLinkTable().
     */
    public function registerAdoptionContributor(
        ApplicationContext $context,
        ?AdoptionContributorRegistry $registry = null,
    ): bool {
        if (!interface_exists(CommerceTenantResolution::class)) {
            return false; // Commerce package itself absent — none of this pack's services are bound.
        }
        if ($registry === null) {
            $container = $context->getContainer();
            if (!$container->has(AdoptionContributorRegistry::class)) {
                return false;
            }
            /** @var AdoptionContributorRegistry $registry */
            $registry = $container->get(AdoptionContributorRegistry::class);
        }

        foreach ($registry->all() as $existing) {
            if ($existing->id() === CommerceAdoptionContributor::ID) {
                return true; // already registered — idempotent no-op.
            }
        }

        $registry->register(app($context, CommerceAdoptionContributor::class));

        return true;
    }

    /**
     * Task 11: register {@see ProductStoryContributor} with the shared
     * {@see StarterContributorRegistry} — the design spec §9 seam that lets an installed pack
     * participate in the fixed pages/category/post starter set without the app-owned
     * `ContentTypeKind` referencing this pack's namespace. Called ONLY from inside the
     * `thallo.commerce` capability-enabled branch of {@see boot()} (unlike
     * {@see registerProductLinkTable()}/{@see registerAdoptionContributor()}, which are
     * maintenance infrastructure and stay unconditional) -- the Product story type is
     * user-facing batteries-included content, design spec §9.
     *
     * Registering merely makes the definition ELIGIBLE for the next fresh-tenant provisioning
     * run or `thallo:tenant:sync` sweep -- it is a pure in-memory registry mutation (no
     * `Connection`/query-builder dependency reaches this method at all) and therefore performs
     * zero tenant-data writes by construction; it never touches an existing tenant's
     * `content_types` table itself.
     *
     * The registry is an injectable seam (defaults to a container lookup) so this is
     * unit-testable without a full capability-enabled boot, mirroring
     * registerProductLinkTable()/registerAdoptionContributor() above.
     */
    public function registerStarterContributor(
        ApplicationContext $context,
        ?StarterContributorRegistry $registry = null,
    ): bool {
        if (!interface_exists(CommerceTenantResolution::class)) {
            return false; // Commerce package itself absent — none of this pack's services are bound.
        }
        if ($registry === null) {
            $container = $context->getContainer();
            if (!$container->has(StarterContributorRegistry::class)) {
                return false;
            }
            /** @var StarterContributorRegistry $registry */
            $registry = $container->get(StarterContributorRegistry::class);
        }

        foreach ($registry->all() as $existing) {
            if ($existing instanceof ProductStoryContributor) {
                return true; // already registered — idempotent no-op.
            }
        }

        $registry->register(new ProductStoryContributor());

        return true;
    }

    /**
     * Push {@see ShopPatternsContributor} into the shared {@see PatternContributorRegistry} (sections
     * and templates design §6) — the {@see self::registerStarterContributor()} shape: idempotent by
     * id, and the registry injectable so it can be exercised without a boot.
     */
    public function registerPatternContributor(
        ApplicationContext $context,
        ?PatternContributorRegistry $registry = null,
    ): bool {
        if ($registry === null) {
            $container = $context->getContainer();
            if (!$container->has(PatternContributorRegistry::class)) {
                return false;
            }
            /** @var PatternContributorRegistry $registry */
            $registry = $container->get(PatternContributorRegistry::class);
        }

        $pages = true;
        foreach ($registry->all() as $existing) {
            if ($existing->id() === ShopPatternsContributor::ID) {
                $pages = false; // already registered — idempotent no-op.
            }
        }
        if ($pages) {
            $registry->register(new ShopPatternsContributor());
        }

        // The product page's and the shop's layout patterns, beside the surfaces they serve.
        foreach ($registry->layoutContributors() as $existing) {
            if ($existing->id() === ShopLayoutPatternsContributor::ID) {
                return true;
            }
        }
        $container = $context->getContainer();
        $registry->registerLayout(new ShopLayoutPatternsContributor(
            $container->get(ProductSurface::class),
            $container->get(ShopIndexSurface::class),
            $container->get(ShopCategorySurface::class),
        ));

        return true;
    }

    /**
     * Slice-2 Task 11 (storefront-rendering spec §5.2/§10): register
     * {@see ShopBlockTypesContributor} with the shared {@see StarterBlockTypeRegistry} — the
     * exact {@see self::registerStarterContributor()} pattern immediately above, applied to
     * block types instead of content types. Called UNCONDITIONALLY from {@see boot()}: the
     * definitions carry `requiresCapability: thallo.commerce`, and the app applies that gate
     * (seeded only while on; hidden from the listing, never deleted, while off).
     *
     * A pure in-memory registry mutation (no `Connection`/query-builder dependency reaches this
     * method): it makes the definitions ELIGIBLE for seeding (first request after the capability
     * turns on; fresh-tenant provisioning; `thallo:tenant:sync --kind=block_type`), and never
     * itself writes a `block_types` row.
     *
     * The registry is an injectable seam (defaults to a container lookup) so this is
     * unit-testable without a full capability-enabled boot, mirroring
     * registerStarterContributor() above.
     */
    /**
     * Add the product page (type layouts plan C1), the shop home and the category pages (plan C2) to
     * core's layout surfaces; idempotent by key.
     */
    private function registerLayoutSurface(ApplicationContext $context): void
    {
        $container = $context->getContainer();
        if (!$container->has(\Thallo\Contracts\Layouts\LayoutSurfaceRegistry::class)) {
            return;
        }
        $registry = $container->get(\Thallo\Contracts\Layouts\LayoutSurfaceRegistry::class);
        foreach (
            [
                \Thallo\Commerce\Layouts\ProductSurface::class,
                \Thallo\Commerce\Layouts\ShopIndexSurface::class,
                \Thallo\Commerce\Layouts\ShopCategorySurface::class,
            ] as $surface
        ) {
            $registry->register($container->get($surface));
        }
    }

    /** The search pack's index while it is installed; otherwise changes go nowhere. */
    private static function searchIndex(ContainerInterface $container): \Thallo\Contracts\Search\SearchIndex
    {
        return $container->has(\Thallo\Contracts\Search\SearchIndex::class)
            ? $container->get(\Thallo\Contracts\Search\SearchIndex::class)
            : new \Thallo\Commerce\Search\NoSearchIndex();
    }

    private function registerProductsSearchSource(ApplicationContext $context): void
    {
        $container = $context->getContainer();
        if (!$container->has(\Thallo\Contracts\Search\SearchSourceRegistry::class)) {
            return; // the search pack is not installed
        }
        $container->get(\Thallo\Contracts\Search\SearchSourceRegistry::class)->register(
            new \Thallo\Commerce\Search\ProductsSearchContributor($container, $context),
        );
    }

    public function registerShopBlockTypeContributor(
        ApplicationContext $context,
        ?StarterBlockTypeRegistry $registry = null,
    ): bool {
        // No engine probe: the contributor is a pure list of definitions (no engine service is
        // touched), and it must be declared even when the engine is absent or disabled so the
        // app can hide the pack's rows — the definitions' `requiresCapability` carries the gate.
        if ($registry === null) {
            $container = $context->getContainer();
            if (!$container->has(StarterBlockTypeRegistry::class)) {
                return false;
            }
            /** @var StarterBlockTypeRegistry $registry */
            $registry = $container->get(StarterBlockTypeRegistry::class);
        }

        // The shop blocks, the product page's field blocks the product layout places (type layouts
        // plan C1), and the shop home and category pages' blocks their layouts place (plan C2) —
        // each registered once.
        $registered = array_map(static fn (object $c): string => $c::class, $registry->all());
        $contributors = [
            ShopBlockTypesContributor::class, ProductFieldBlocksContributor::class, ShopLayoutBlocksContributor::class,
        ];
        foreach ($contributors as $class) {
            if (!in_array($class, $registered, true)) {
                $registry->register(new $class());
            }
        }

        return true;
    }

    /**
     * Task 7 (storefront-rendering spec §3/§5.1/§5.2): eagerly resolves {@see ShopUrlGenerator}
     * — validating/normalizing `thallo-commerce.shop_prefix` NOW, at boot, rather than lazily on
     * the first request that happens to need it — then registers the reserved-path contribution
     * ({@see ShopReservedPathContributor}: `{prefix}`, `cart`, `_shop` as of task 9; `checkout`
     * is still a later task's own contribution once that route exists) with the shared
     * {@see RenderContributionRegistry}.
     *
     * Called UNCONDITIONALLY from {@see boot()} (outside the `thallo.commerce` capability gate):
     * the whole point of the reserved-path contribution is that Render's `/{path}` catch-all must
     * never serve a builder page at the shop prefix path EVEN WHILE the capability is disabled
     * (disabling it only removes this pack's OWN routes, registered separately inside the gate).
     * The TEMPLATE-path contribution is deliberately NOT here — it is user-facing rendered
     * surface and registers inside the gate ({@see self::registerShopTemplatePaths()}).
     *
     * Soft-resolves {@see RenderContributionRegistry} (thallo-render may be absent/inactive) —
     * but the ShopUrlGenerator resolution above always runs first and always throws loudly on a
     * bad prefix, regardless of whether render's registry is even bound.
     */
    private function registerShopUrlContribution(ApplicationContext $context): void
    {
        if (!interface_exists(CommerceTenantResolution::class)) {
            return; // Commerce package itself absent — none of this pack's services are bound.
        }
        $container = $context->getContainer();
        // Eager resolution is the boot-time validation: a misconfigured shop_prefix throws here.
        $urls = $container->get(ShopUrlGenerator::class);

        if (!$container->has(RenderContributionRegistry::class)) {
            return; // thallo-render absent/inactive — nothing to contribute to.
        }
        /** @var RenderContributionRegistry $registry */
        $registry = $container->get(RenderContributionRegistry::class);
        $registry->registerReservedPaths(new ShopReservedPathContributor($urls->prefix));
    }

    /**
     * The store's categories and tags as block-field choices (product grid spec §5.3) — the Product
     * grid's Categories and Tags dropdowns. Capability-enabled branch only, like the template paths.
     */
    private function registerFieldOptionSources(ApplicationContext $context): void
    {
        $container = $context->getContainer();
        if (
            !interface_exists(CommerceTenantResolution::class)
            || !$container->has(\Thallo\Contracts\Fields\FieldOptionSourceRegistry::class)
        ) {
            return;
        }
        $registry = $container->get(\Thallo\Contracts\Fields\FieldOptionSourceRegistry::class);
        $tenants = $container->get(CommerceTenantResolution::class);
        $registry->register(new \Thallo\Commerce\Fields\CategoryOptionSource(
            $context,
            $tenants,
            new \Glueful\Extensions\Commerce\Catalog\CategoryRepository(),
        ));
        $registry->register(new \Thallo\Commerce\Fields\TagOptionSource(
            $context,
            $tenants,
            new \Glueful\Extensions\Commerce\Catalog\TagRepository(),
        ));
    }

    /**
     * While Commerce is off its templates are no part of the site, but a theme may hold changed copies of
     * them, which need the others. Checking the theme has to know that those are not missing.
     */
    private function registerSwitchedOffShopTemplatePaths(ApplicationContext $context): void
    {
        $container = $context->getContainer();
        if ($container->has(RenderContributionRegistry::class)) {
            $container->get(RenderContributionRegistry::class)
                ->registerSwitchedOffTemplatePaths(new ShopTemplatePathContributor(), 'Commerce');
        }
    }

    /**
     * The pack template dir contribution (capability-boundary pin) — called from boot()'s
     * `thallo.commerce`-ENABLED branch only, unlike the reserved-path contribution above.
     * Same soft-resolve posture (thallo-render may be absent/inactive).
     */
    private function registerShopTemplatePaths(ApplicationContext $context): void
    {
        if (!interface_exists(CommerceTenantResolution::class)) {
            return; // Commerce package itself absent — none of this pack's services are bound.
        }
        $container = $context->getContainer();
        if (!$container->has(RenderContributionRegistry::class)) {
            return; // thallo-render absent/inactive — nothing to contribute to.
        }
        /** @var RenderContributionRegistry $registry */
        $registry = $container->get(RenderContributionRegistry::class);
        $registry->registerTemplatePaths(new ShopTemplatePathContributor());
        // The storefront stylesheet rides inside the theme artifact (visual builder spec §2.2).
        $registry->registerStylesheets(new ShopStylesheetContributor());
    }
}
