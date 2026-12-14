<?php

declare(strict_types=1);

namespace Thallo\Commerce\Adoption;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Database\Exceptions\DatabaseException;
use Glueful\Extensions\Commerce\Support\DiagnosticsReport;
use Glueful\Extensions\Commerce\Tenancy\TenantAdopter;
use Thallo\Tenancy\Adoption\AdoptionContributor;
use Thallo\Tenancy\Adoption\AdoptionRefusedException;
use Thallo\Tenancy\Adoption\AdoptsLate;
use Thallo\Tenancy\System\SystemFlags;

/**
 * Commerce-Slice-1 Task 10: the pack's {@see AdoptionContributor} (design spec §8.1). Runs
 * during `TenancyEnablement::confirm()`'s RETROFITTING step, as trusted system-context work,
 * AFTER the default tenant has been provisioned and the schema widened but BEFORE enforcement
 * activation — with the retrofit write-barrier UP the entire time
 * ({@see \Thallo\Tenancy\Retrofit\RetrofitWriteBarrierInterceptor}).
 *
 * The barrier only refuses builder mutations against tables listed in
 * {@see \Thallo\Tenancy\ThalloTenantTables} (core Thallo-owned tables) — verified by reading
 * the interceptor's owned-table match, which returns BEFORE ever consulting the guard for any
 * table not in that list. `thallo_commerce_product_links` (pack-owned) and every Commerce table
 * this contributor touches (via {@see TenantAdopter}) are outside that list, so both writes below
 * pass through the barrier untouched — there is nothing to bypass or coordinate with; this
 * contributor simply writes through the ordinary query builder like any other pack-owned write.
 *
 * `adopt()` is ONE operation: rekey this pack's own sentinel link rows, then delegate to
 * Commerce's existing {@see TenantAdopter::adopt()} — each package keeps ownership of what
 * adoption means for its own schema (design spec §8.1). Both halves are naturally idempotent
 * under a retry (`TenancyEnablement::retry()` re-invokes every registered contributor from
 * scratch): the link rekey is a plain `WHERE tenant_uuid = ''` update (zero matching rows on a
 * second call is a silent no-op), and `TenantAdopter::adopt()` itself is idempotent by
 * construction — its "mixed data" refusal only fires for rows belonging to some OTHER tenant
 * (`tenant_uuid NOT IN ('', $tenantUuid)`), never for rows already adopted into the SAME tenant
 * this call targets, and its rekey step is gated by `count(sentinel rows) > 0` per table, so a
 * second call touching zero remaining sentinel rows performs no writes and returns cleanly
 * instead of throwing. No additional "skip when zero sentinel rows remain" guard is needed on
 * top of that — the app's `PurgeAdoptionTest` suite proves this with a real second invocation.
 */
final class CommerceAdoptionContributor implements AdoptsLate
{
    public const ID = 'thallo.commerce';

    private const LINK_TABLE = 'thallo_commerce_product_links';

    /**
     * The payment-link delivery ledger (payment-links spec §2.4, which names tenant adoption as
     * part of that table's contract). Adopted by the same sentinel rekey as the link table: a
     * pre-tenancy install's delivery rows carry `tenant_uuid = ''` and must join the default
     * tenant, or the ledger's tenant-scoped idempotency unique would arbitrate against rows the
     * post-enablement request can no longer see — turning a replay into a fresh send.
     */
    private const DELIVERY_TABLE = 'thallo_commerce_payment_link_deliveries';

    /**
     * Cleanup-train Task 10: every pack-owned tenant table, in registration order. The last two
     * were the gap this task closed — both are keyed `(tenant_uuid, …)` UNIQUE, so a pre-tenancy
     * install's `tenant_uuid = ''` rows that never joined the default tenant keep arbitrating
     * against rows the post-enablement request can no longer see: a slug reservation the
     * storefront cannot find but the unique still refuses, and a checkout idempotency key whose
     * completed attempt is invisible, turning a replay into a SECOND order.
     *
     * @var list<string>
     */
    private const PACK_TABLES = [
        self::LINK_TABLE,
        self::DELIVERY_TABLE,
        'thallo_commerce_product_slugs',
        'thallo_commerce_checkout_attempts',
    ];

    /** @param bool $active whether Commerce's own extension is on in this process */
    public function __construct(
        private readonly Connection $connection,
        private readonly ?TenantAdopter $adopter,
        private readonly ?SystemFlags $flags = null,
        private readonly bool $active = true,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    /**
     * The pack's own link table plus every table Commerce's `TenantAdopter` rekeys — proven
     * registered by `FinalizationProbe` before enforcement may report ON (design spec §8.1).
     * `DiagnosticsReport::tenantTables()` is a plain static method (no container/DI dependency),
     * so it is always callable once glueful/commerce's classes are autoloadable (a hard composer
     * dependency of this pack, design spec §3) regardless of whether Commerce's OWN provider is
     * active in this process — the `class_exists()` guard below is a defensive belt for the
     * Commerce-package-genuinely-absent edge case, not the expected inactive-provider case.
     *
     * @return list<string>
     */
    public function tables(): array
    {
        if (!class_exists(DiagnosticsReport::class)) {
            return self::PACK_TABLES;
        }

        return [...self::PACK_TABLES, ...DiagnosticsReport::tenantTables()];
    }

    public function adopt(ApplicationContext $context, string $tenantUuid): void
    {
        if ($this->flags?->schemaState() === 'widened') {
            $this->adoptLate($context, $tenantUuid);
            return;
        }
        $this->adoptPackRows($tenantUuid);
        try {
            $this->connection->transaction(fn () => $this->adoptCommerceRows($context, $tenantUuid));
        } catch (\Throwable $e) {
            // A store that is switched off must not stop the site from getting its workspaces; its rows
            // stay as they are, and `thallo:tenancy:diagnose` names them.
            if ($this->active || !self::cannotJoin($e)) {
                throw $e;
            }
        }
    }

    public function unfinished(): ?string
    {
        $counts = $this->unassignedCounts();
        if ($counts === []) {
            return null;
        }
        $named = [];
        foreach (['commerce_products' => 'product', 'commerce_orders' => 'order'] as $table => $name) {
            $n = $counts[$table] ?? 0;
            if ($n > 0) {
                $named[] = $n . ' ' . $name . ($n === 1 ? '' : 's');
            }
        }
        $total = array_sum($counts);
        if ($named === []) {
            $named[] = $total . ($total === 1 ? ' row' : ' rows') . ' of shop data';
        }
        $one = count($named) === 1 && str_starts_with($named[0], '1 ');

        return implode(' and ', $named) . ' from before this site had workspaces '
            . ($one ? 'belongs' : 'belong') . ' to no workspace and ' . ($one ? 'is' : 'are') . ' not shown.';
    }

    /** Once the schema is widened, Commerce always has a workspace: no work can hold the old rows. */
    public function closesTheGate(): bool
    {
        return false;
    }

    /** All of it or nothing: a store must not be split between no workspace and the first one. */
    private function adoptLate(ApplicationContext $context, string $tenantUuid): void
    {
        $left = $this->unfinished();
        try {
            $this->connection->transaction(function () use ($context, $tenantUuid): void {
                $this->adoptPackRows($tenantUuid);
                $this->adoptCommerceRows($context, $tenantUuid);
            });
        } catch (\Throwable $e) {
            if (!self::cannotJoin($e)) {
                throw $e;
            }
            throw new AdoptionRefusedException(
                'Commerce works, but ' . $left . ' This could not join the first workspace, because there is '
                . 'newer shop data in the workspaces already. Nothing was moved or deleted.',
                previous: $e,
            );
        }
    }

    private function adoptPackRows(string $tenantUuid): void
    {
        foreach (self::PACK_TABLES as $table) {
            $this->connection->table($table)
                ->where('tenant_uuid', '')
                ->update(['tenant_uuid' => $tenantUuid]);
        }
    }

    /**
     * TenantAdopter refuses once another workspace has rows, so it is only asked when there is
     * something to move: adoption also runs when Commerce is switched on later.
     */
    private function adoptCommerceRows(ApplicationContext $context, string $tenantUuid): void
    {
        $rows = array_diff_key($this->unassignedCounts(), array_flip(self::PACK_TABLES));
        if ($this->adopter !== null && $rows !== []) {
            $this->adopter->adopt($context, $tenantUuid);
        }
    }

    /** Rows on both sides: TenantAdopter's own refusal, or a key that the workspace already has. */
    private static function cannotJoin(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && DatabaseException::extractSqlState($cause) === '23505') {
                return true;
            }
            if (str_starts_with($cause->getMessage(), 'Commerce tenancy adoption refused')) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> table => its rows with no workspace; only tables that have some */
    private function unassignedCounts(): array
    {
        // Commerce's tables do not exist before it is first switched on.
        $schema = $this->connection->getSchemaBuilder();
        $counts = [];
        foreach ($this->tables() as $table) {
            $count = $schema->hasTable($table)
                ? (int) $this->connection->table($table)->where('tenant_uuid', '')->count()
                : 0;
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }

        return $counts;
    }
}
