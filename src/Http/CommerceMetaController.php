<?php

declare(strict_types=1);

namespace Thallo\Commerce\Http;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Support\CommerceSettings;
use Glueful\Extensions\Commerce\Support\Money;
use Glueful\Http\Response;
use Glueful\Interfaces\Permission\PermissionStandards;
use Glueful\Routing\Attributes\ApiOperation;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Commerce\Email\RichEmailAvailability;
use Thallo\Commerce\Shop\StorefrontPreviewUrlBuilder;
use Thallo\Contracts\Authorization\PermissionRequirementAuthority;
use Glueful\Extensions\Commerce\Contracts\CostAccessPolicy;

use function config;

/**
 * `GET /v1/admin/commerce/meta` (Task 8, admin-commerce-area plan slice 3, design spec §4.3):
 * the single settings/entitlement probe the Commerce admin SPA area consumes once and shares
 * across every page and editor panel (currency formatting, the storefront preview link, the
 * stock report's default threshold, and the two server-computed permission flags that decide
 * whether mutation controls render).
 *
 * `currency_exponent` is derived from Commerce's OWN authoritative
 * {@see Money::exponentFor()} — never a Thallo-local currency map and never a silent
 * default-to-2 fallback. An unrecognised configured currency code is a deployment error: it
 * throws {@see CommerceConfigurationException}, left uncaught here so it renders as a stable
 * 500 (see that class's own docblock), never a guessed exponent.
 *
 * `can_view`/`can_manage` are computed via the SAME {@see PermissionRequirementAuthority}
 * contract (design spec §4.2) the `content_permission` route middleware evaluates against — the
 * engine app's own service provider binds this neutral contract to the SAME shared concrete
 * authority instance the middleware resolves (a first-party pack may not depend on the engine
 * app's namespace directly, hence the contract seam). `can_view` is
 * `allows($request, ['commerce.view'])` (a `commerce.manage` grant satisfies it too, via the
 * capability catalog's declared implication) and `can_manage` is
 * `allows($request, ['commerce.manage'])`. No `effective(view) || effective(manage)` — or any
 * other reproduction of the implication rule — lives here; both flags defer entirely to the
 * authority.
 *
 * `shop_index_url` is the absolute, selected-workspace storefront index URL from the SAME
 * {@see StorefrontPreviewUrlBuilder} the product-link projection uses (Task 5/7) — no storefront
 * URL template is ever exposed to the client. It is null while the workspace has no public address
 * (no verified domain and no base domain), so the rest of the meta still answers.
 *
 * `can_attach_user` (admin-order-creation cycle 2, Task 12, design spec §2.3) is a CLOSED
 * conjunction of THREE independent gates, all required — a `false` from any one is a `false`
 * flag, no partial credit: `users.user_lookup.enabled` (the master switch for the user-lookup
 * surface at all) AND `users.user_lookup.list.enabled` (the `GET /users` COLLECTION switch —
 * consulted by `glueful/users`' own `UsersServiceProvider::boot()` only INSIDE the parent's
 * branch, {@see \Glueful\Extensions\Users\UsersServiceProvider}, so `list.enabled=true` with the
 * parent off still means `GET /users` is a 404 — this flag must never claim otherwise) AND the
 * effective `users.view` permission, computed via the SAME {@see PermissionRequirementAuthority}
 * mechanism as `can_view`/`can_manage` above — never a second, parallel authorization path.
 * `PermissionStandards::PERMISSION_USERS_VIEW` is the framework's own CORE_PERMISSION slug
 * (`'users.view'`), not a Thallo-local string literal.
 *
 * `email_available` (payment links Task 12, payment-links spec §2.4) is MANDATORY — it is emitted
 * on every response, unconditionally, and is not contingent on any SPA implementation preference.
 * It is computed through the SAME {@see RichEmailAvailability} authority
 * {@see \Thallo\Commerce\Email\PaymentRequestMailer} refuses on, so the admin card's
 * disabled-with-reason Send control and the endpoint's own 503 can never disagree about whether
 * this install can email a payment link. Absence of a rich email channel is a `false` here, never
 * a boot failure and never a missing key.
 */
final class CommerceMetaController
{
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly PermissionRequirementAuthority $authority,
        private readonly StorefrontPreviewUrlBuilder $previewUrls,
        private readonly RichEmailAvailability $email,
        private readonly CostAccessPolicy $costs,
    ) {
    }

    /**
     * @return array{
     *     currency:string,
     *     currency_exponent:int,
     *     shop_index_url:string|null,
     *     low_stock_threshold:int,
     *     can_view:bool,
     *     can_manage:bool,
     *     can_attach_user:bool,
     *     email_available:bool,
     *     can_view_costs:bool,
     *     can_edit_costs:bool,
     *     manual_discount_max_bps:int,
     * }
     */
    #[ApiOperation(
        summary: 'Commerce admin settings + effective permission flags',
        tags: ['Thallo Commerce'],
    )]
    public function meta(Request $request): Response
    {
        $currency = CommerceSettings::currency($this->context);
        $exponent = Money::exponentFor($currency);
        if ($exponent === null) {
            throw new CommerceConfigurationException(
                'commerce.currency',
                "unrecognised ISO 4217 currency code '{$currency}'.",
            );
        }

        $userLookupEnabled = (bool) config($this->context, 'users.user_lookup.enabled', false);
        $userLookupListEnabled = (bool) config($this->context, 'users.user_lookup.list.enabled', false);
        $canViewUsers = $this->authority->allows($request, [PermissionStandards::PERMISSION_USERS_VIEW]);

        return Response::success([
            'currency' => $currency,
            'currency_exponent' => $exponent,
            'shop_index_url' => $this->shopIndexUrl(),
            'low_stock_threshold' => CommerceSettings::lowStockThreshold($this->context),
            'can_view' => $this->authority->allows($request, ['commerce.view']),
            'can_manage' => $this->authority->allows($request, ['commerce.manage']),
            'can_attach_user' => $userLookupEnabled && $userLookupListEnabled && $canViewUsers,
            'email_available' => $this->email->isAvailable(),
            'can_view_costs' => $this->costs->canViewCost($this->context, $request),
            'can_edit_costs' => $this->costs->canEditCost($this->context, $request),
            // The manual discount limit in force (store setting, else server config), in basis
            // points; 10000 = no limit. Shown beside the fields only — a refusal always carries
            // Commerce's own message, never this possibly stale value.
            'manual_discount_max_bps' => CommerceSettings::draftManualDiscountMaxBps($this->context),
        ]);
    }

    /** The storefront index URL, or null when the workspace has no public address to link to. */
    private function shopIndexUrl(): ?string
    {
        try {
            return $this->previewUrls->shopIndexUrl($this->context);
        } catch (\RuntimeException) {
            return null;
        }
    }
}
