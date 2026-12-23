<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\Tests\App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Stijnhau\InactiveAccountBundle\Model\ActivityTrait;
use Stijnhau\InactiveAccountBundle\Model\ActivityUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity]
#[ORM\Table(name: 'app_user')]
class User implements ActivityUserInterface, UserInterface
{
    use ActivityTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    public bool $closed = false;

    #[ORM\Column]
    public bool $banned = false;

    /** @param non-empty-string $name */
    public function __construct(#[ORM\Column] public string $name)
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRoles(): array
    {
        return ['ROLE_USER'];
    }

    public function getUserIdentifier(): string
    {
        return $this->name;
    }
}
