<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\Model;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** The columns of an ActivityUserInterface entity. Make a migration after adding it. */
trait ActivityTrait
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastActiveAt = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $inactivityWarnedAt = null;

    public function getLastActiveAt(): ?\DateTimeImmutable
    {
        return $this->lastActiveAt;
    }

    public function getInactivityWarnedAt(): ?\DateTimeImmutable
    {
        return $this->inactivityWarnedAt;
    }
}
