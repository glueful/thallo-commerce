<?php

declare(strict_types=1);

namespace Thallo\Commerce\Staff;

use Glueful\Bootstrap\ApplicationContext;

/**
 * {@see ActorNameDirectory} over glueful/users' `users` and `profiles` tables, in one query: the
 * profile's first and last name when either is set, else the username. A deleted user (no row,
 * or `deleted_at` set) has no name here.
 */
final class UserActorNameDirectory implements ActorNameDirectory
{
    public function __construct(private readonly ApplicationContext $context)
    {
    }

    public function namesFor(array $userUuids): array
    {
        $userUuids = array_values(array_unique(array_filter($userUuids, static fn ($u) => $u !== '')));
        if ($userUuids === []) {
            return [];
        }

        $rows = db($this->context)->table('users')
            ->select(['users.uuid', 'users.username', 'profiles.first_name', 'profiles.last_name'])
            ->leftJoin('profiles', 'profiles.user_uuid', '=', 'users.uuid')
            ->whereIn('users.uuid', $userUuids)
            ->whereNull('users.deleted_at')
            ->get();

        $names = [];
        foreach ($rows as $row) {
            $full = trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? ''));
            $names[(string) $row['uuid']] = $full !== '' ? $full : (string) ($row['username'] ?? '');
        }

        return $names;
    }
}
