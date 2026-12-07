<?php

declare(strict_types=1);

namespace Thallo\Commerce\Authorization;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Contracts\CostAccessPolicy;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\Authorization\PermissionRequirementAuthority;

/**
 * Thallo's answer to Commerce's cost questions (cost, barcode and scanning design §4): "View costs"
 * (`commerce.costs.view`) and "Edit costs" (`commerce.costs.edit`, which implies view), decided by
 * the same authority the `content_permission` route middleware uses, so a workspace's own role
 * decides inside that workspace. Commerce strips and refuses; this only says yes or no.
 *
 * Editing requires viewing as well, even if a grant ever carried edit alone.
 */
final class ThalloCostAccessPolicy implements CostAccessPolicy
{
    public const VIEW = 'commerce.costs.view';
    public const EDIT = 'commerce.costs.edit';

    public function __construct(private readonly PermissionRequirementAuthority $authority)
    {
    }

    public function canViewCost(ApplicationContext $context, Request $request): bool
    {
        return $this->authority->allows($request, [self::VIEW]);
    }

    public function canEditCost(ApplicationContext $context, Request $request): bool
    {
        return $this->authority->allows($request, [self::EDIT]) && $this->canViewCost($context, $request);
    }
}
