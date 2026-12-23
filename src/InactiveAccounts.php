<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Stijnhau\InactiveAccountBundle\Model\ActivityUserInterface;

/**
 * Warns users who stay away, and closes the account of those who still don't come back. Run cleanUp() daily.
 *
 * Nobody is closed without a warning that is at least the whole grace period old, and any activity clears the warning.
 */
final readonly class InactiveAccounts
{
    /**
     * @param InactiveAccountPolicyInterface<ActivityUserInterface> $policy
     * @param class-string<ActivityUserInterface>                   $userClass
     */
    public function __construct(
        private ManagerRegistry $registry,
        private EntityManagerInterface $entityManager,
        private InactiveAccountPolicyInterface $policy,
        private ClockInterface $clock,
        private ?LoggerInterface $logger,
        private string $userClass,
        private string $warnAfter,
        private string $gracePeriod,
        private int $batchSize,
    ) {
    }

    /** As configured, such as "180 days". */
    public function warnAfter(): string
    {
        return $this->warnAfter;
    }

    /** As configured, such as "30 days". */
    public function gracePeriod(): string
    {
        return $this->gracePeriod;
    }

    /** Records that the user is here now, which also takes back a warning. */
    public function seen(ActivityUserInterface $user): void
    {
        // A query rather than the entity: most requests never flush, and one that does shouldn't depend on this.
        $this->update('u.lastActiveAt = :now, u.inactivityWarnedAt = NULL', 'u.id = :id', ['id' => $user->getId()], ['now' => $this->now()]);
    }

    public function cleanUp(): CleanUpResult
    {
        $now = $this->now();
        $inactiveSince = $now->modify('-'.$this->warnAfter);
        $warnedBefore = $now->modify('-'.$this->gracePeriod);

        // From before anything was recorded: their time starts today.
        $this->update('u.lastActiveAt = :now', 'u.lastActiveAt IS NULL', [], ['now' => $now]);
        $this->withdrawWarningsOfExempt($now);

        $failed = 0;
        $toWarn = fn (): QueryBuilder => $this->inactive($now, $inactiveSince)->andWhere('u.inactivityWarnedAt IS NULL');
        $warned = $this->each($toWarn, function (ActivityUserInterface $user) use ($now, $inactiveSince): void {
            $this->policy->warn($user, $now->modify('+'.$this->gracePeriod));
            // Not when they came back in the meantime: that warning would count the next time they stay away.
            $this->update('u.inactivityWarnedAt = :now', 'u.id = :id AND u.lastActiveAt < :since', ['id' => $user->getId()], ['now' => $now, 'since' => $inactiveSince]);
            $this->entityManager->refresh($user);
        }, $failed);

        $toClose = fn (): QueryBuilder => $this->inactive($now, $inactiveSince)
            ->andWhere('u.inactivityWarnedAt <= :warnedBefore')
            ->setParameter('warnedBefore', $warnedBefore, $this->type('inactivityWarnedAt'));
        $closed = $this->each($toClose, function (ActivityUserInterface $user): void {
            $id = $user->getId();
            $lastActive = $user->getLastActiveAt()?->format('Y-m-d');
            $this->policy->close($user);
            $this->logger?->notice('Closed account {id}, last active on {last_active}.', ['id' => $id, 'last_active' => $lastActive]);
        }, $failed);

        if ($warned + $closed + $failed > 0) {
            $this->logger?->info('Inactive accounts: {warned} warned, {closed} closed, {failed} failed.', ['warned' => $warned, 'closed' => $closed, 'failed' => $failed]);
        }

        return new CleanUpResult($warned, $closed, $failed);
    }

    /** Accounts the policy allows to be warned or closed that weren't active since $inactiveSince. */
    private function inactive(\DateTimeImmutable $now, \DateTimeImmutable $inactiveSince): QueryBuilder
    {
        $users = $this->users()
            ->andWhere('u.lastActiveAt < :inactiveSince')
            ->setParameter('inactiveSince', $inactiveSince, $this->type('lastActiveAt'));
        $this->policy->exempt($users, $now);

        return $users;
    }

    /**
     * Someone who is banned for a month after a warning couldn't have come back, so the warning can't count when
     * the ban is over.
     */
    private function withdrawWarningsOfExempt(\DateTimeImmutable $now): void
    {
        $warned = fn (): QueryBuilder => $this->users()->select('u.id')->andWhere('u.inactivityWarnedAt IS NOT NULL');
        $notExempt = $warned();
        $this->policy->exempt($notExempt, $now);

        $exempt = array_diff($warned()->getQuery()->getSingleColumnResult(), $notExempt->getQuery()->getSingleColumnResult());
        foreach (array_chunk($exempt, 500) as $ids) {
            $this->update('u.inactivityWarnedAt = NULL', 'u.id IN (:ids)', ['ids' => $ids]);
        }
    }

    /**
     * @param \Closure(): QueryBuilder              $due
     * @param \Closure(ActivityUserInterface): void $action
     *
     * @return int how many succeeded
     */
    private function each(\Closure $due, \Closure $action, int &$failed): int
    {
        // Longest away first; the rest wait for the next run.
        $ids = $due()->select('u.id')
            ->orderBy('u.lastActiveAt', 'ASC')->addOrderBy('u.id', 'ASC')
            ->setMaxResults($this->batchSize)
            ->getQuery()->getSingleColumnResult();

        $done = 0;
        foreach ($ids as $id) {
            try {
                // Asked again just before: they may have come back while the others were handled.
                $user = $due()->andWhere('u.id = :id')->setParameter('id', $id)
                    ->getQuery()->setHint(Query::HINT_REFRESH, true)->getOneOrNullResult();
                if (null === $user) {
                    continue;
                }
                $action($user);
                ++$done;
            } catch (\Throwable $e) {
                ++$failed;
                $this->logger?->error('Handling inactive account {id} failed: {message}', ['id' => $id, 'message' => $e->getMessage(), 'exception' => $e]);
                // Nothing half-done may be saved along with the next account.
                if ($this->entityManager->isOpen()) {
                    $this->entityManager->clear();
                } else {
                    // A failed transaction closes the entity manager.
                    $this->registry->resetManager();
                }
            }
        }

        return $done;
    }

    private function users(): QueryBuilder
    {
        return $this->entityManager->createQueryBuilder()->select('u')->from($this->userClass, 'u');
    }

    /**
     * @param array<string, mixed>              $parameters
     * @param array<string, \DateTimeImmutable> $times
     */
    private function update(string $set, string $where, array $parameters, array $times = []): void
    {
        $query = $this->entityManager->createQuery(\sprintf('UPDATE %s u SET %s WHERE %s', $this->userClass, $set, $where));
        foreach ($parameters as $name => $value) {
            $query->setParameter($name, $value);
        }
        foreach ($times as $name => $value) {
            // The column's own type: with or without a time zone.
            $query->setParameter($name, $value, $this->type('lastActiveAt'));
        }
        $query->execute();
    }

    private function type(string $field): ?string
    {
        return $this->entityManager->getClassMetadata($this->userClass)->getTypeOfField($field);
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
