<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle;

use Doctrine\ORM\QueryBuilder;
use Stijnhau\InactiveAccountBundle\Model\ActivityUserInterface;

/**
 * What only your app knows: who is left alone, what the warning says, and what closing an account means.
 *
 * @template T of ActivityUserInterface
 */
interface InactiveAccountPolicyInterface
{
    /**
     * Add conditions that leave out every account that must never be warned or closed, with "u" as the user's alias:
     * accounts that are closed already, admins, and anyone who can't sign in to stop it, such as during a temporary ban.
     *
     * An account that is left out loses an earlier warning, so it is warned again when it no longer is.
     * It's a query, not a check per user, so that these accounts never fill up a batch.
     */
    public function exempt(QueryBuilder $users, \DateTimeImmutable $now): void;

    /**
     * Tell them to come back before $deadline. When this throws, they aren't counted as warned and it is tried again.
     *
     * @param T $user
     */
    public function warn(ActivityUserInterface $user, \DateTimeImmutable $deadline): void;

    /**
     * They didn't come back: close the account. It has to be exempt afterwards.
     *
     * @param T $user
     */
    public function close(ActivityUserInterface $user): void;
}
