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

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $bannedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $bannedUntil = null;

    /** @var list<string> */
    #[ORM\Column]
    public array $roles = [];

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
        return [...$this->roles, 'ROLE_USER'];
    }

    public function getUserIdentifier(): string
    {
        return $this->name;
    }
}
