<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\Messenger;

use Stijnhau\InactiveAccountBundle\InactiveAccounts;

final readonly class CleanUpInactiveAccountsHandler
{
    public function __construct(private InactiveAccounts $accounts)
    {
    }

    public function __invoke(CleanUpInactiveAccounts $message): void
    {
        $this->accounts->cleanUp();
    }
}
