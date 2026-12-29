<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle;

use Doctrine\ORM\QueryBuilder;

/**
 * The accounts most apps leave alone, for InactiveAccountPolicyInterface::exempt(). Add conditions of your own after it.
 *
 * The user entity needs the fields deletedAt, roles (JSON), bannedAt and bannedUntil, as stijnhau/account-data-bundle
 * and stijnhau/moderation-bundle have them.
 */
final class UsualExemptions
{
    /**
     * Leaves out closed accounts, admins, and users who can't sign in because of a temporary ban. A permanent ban
     * (without bannedUntil) isn't exempt: that account would be kept forever.
     */
    public static function apply(QueryBuilder $users, \DateTimeImmutable $now, string $adminRole = 'ROLE_ADMIN'): void
    {
        $users
            ->andWhere('u.deletedAt IS NULL')
            // CONCAT makes text of the JSON column, which DQL can't look inside and PostgreSQL has no LIKE for.
            ->andWhere("CONCAT(u.roles, '') NOT LIKE :exemptAdminRole")
            ->andWhere('u.bannedAt IS NULL OR u.bannedUntil IS NULL OR u.bannedUntil <= :exemptNow')
            // Names of their own, so that they don't get in the way of the app's parameters.
            ->setParameter('exemptAdminRole', '%'.$adminRole.'%')
            ->setParameter('exemptNow', $now);
    }
}
