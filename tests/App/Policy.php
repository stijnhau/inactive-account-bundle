<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\Tests\App;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Stijnhau\InactiveAccountBundle\InactiveAccountPolicyInterface;
use Stijnhau\InactiveAccountBundle\Model\ActivityUserInterface;
use Stijnhau\InactiveAccountBundle\Tests\App\Entity\User;
use Stijnhau\InactiveAccountBundle\UsualExemptions;

/** @implements InactiveAccountPolicyInterface<User> */
final class Policy implements InactiveAccountPolicyInterface
{
    /** @var list<string> */
    public array $log = [];
    public ?string $failFor = null;
    /** @var (\Closure(User): void)|null */
    public ?\Closure $during = null;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function exempt(QueryBuilder $users, \DateTimeImmutable $now): void
    {
        UsualExemptions::apply($users, $now);
    }

    public function warn(ActivityUserInterface $user, \DateTimeImmutable $deadline): void
    {
        $this->act('warn', $user);
        $this->log[] = \sprintf('warn %s until %s', $user->name, $deadline->format('Y-m-d'));
    }

    public function close(ActivityUserInterface $user): void
    {
        // In a transaction, as real ones are: failing closes the entity manager.
        $this->em->wrapInTransaction(function () use ($user): void {
            $user->deletedAt = new \DateTimeImmutable();
            $this->act('close', $user);
        });
        $this->log[] = 'close '.$user->name;
    }

    private function act(string $what, User $user): void
    {
        if ($this->failFor === $what.' '.$user->name) {
            throw new \RuntimeException('Out of order.');
        }
        if (null !== $this->during) {
            ($this->during)($user);
        }
    }
}
