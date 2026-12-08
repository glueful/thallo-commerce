<?php

declare(strict_types=1);

namespace Thallo\Commerce\Staff;

/**
 * Display names for the staff Commerce records as actors (manual draft discounts design §5).
 * Resolved at read time, so a renamed user shows their current name.
 */
interface ActorNameDirectory
{
    /**
     * One lookup for every uuid. A uuid with no user is absent from the result.
     *
     * @param list<string> $userUuids
     * @return array<string,string> user uuid => display name
     */
    public function namesFor(array $userUuids): array;
}
