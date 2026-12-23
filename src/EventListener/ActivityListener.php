<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\EventListener;

use Psr\Clock\ClockInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Stijnhau\InactiveAccountBundle\InactiveAccounts;
use Stijnhau\InactiveAccountBundle\Model\ActivityUserInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/** Every request of a signed-in user counts as activity, written at most once per interval. */
final readonly class ActivityListener
{
    public function __construct(
        private TokenStorageInterface $tokens,
        private InactiveAccounts $accounts,
        private ClockInterface $clock,
        private int $interval,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokens->getToken();
        // An admin looking around in someone's account isn't that user, and a password alone, before
        // the second factor, doesn't prove it's them either.
        if ($token instanceof SwitchUserToken || $token instanceof TwoFactorTokenInterface) {
            return;
        }

        $user = $token?->getUser();
        if (!$user instanceof ActivityUserInterface || null === $user->getId()) {
            return;
        }

        $last = $user->getLastActiveAt();
        if (null !== $last && null === $user->getInactivityWarnedAt() && $this->clock->now()->getTimestamp() - $last->getTimestamp() < $this->interval) {
            return;
        }

        $this->accounts->seen($user);
    }
}
