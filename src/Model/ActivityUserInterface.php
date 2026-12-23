<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\Model;

/**
 * A user whose activity is followed. The bundle reads and writes the mapped
 * fields "id", "lastActiveAt" and "inactivityWarnedAt" in queries, so keep
 * those names if you don't use ActivityTrait.
 */
interface ActivityUserInterface
{
    public function getId(): ?int;

    /** Null until they are seen, or the cleanup first runs: nobody is inactive because nothing was recorded. */
    public function getLastActiveAt(): ?\DateTimeImmutable;

    /** When they were told to come back; null again as soon as they do. */
    public function getInactivityWarnedAt(): ?\DateTimeImmutable;
}
