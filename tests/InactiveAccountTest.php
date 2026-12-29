<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Stijnhau\InactiveAccountBundle\InactiveAccounts;
use Stijnhau\InactiveAccountBundle\Messenger\CleanUpInactiveAccounts;
use Stijnhau\InactiveAccountBundle\StijnhauInactiveAccountBundle;
use Stijnhau\InactiveAccountBundle\Tests\App\Entity\User;
use Stijnhau\InactiveAccountBundle\Tests\App\Policy;
use Stijnhau\InactiveAccountBundle\Tests\App\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class InactiveAccountTest extends KernelTestCase
{
    private InactiveAccounts $accounts;
    private EntityManagerInterface $em;
    private Policy $policy;
    private MockClock $clock;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->accounts = self::getContainer()->get('test.'.InactiveAccounts::class);
        $this->em = self::getContainer()->get('doctrine.orm.entity_manager');
        $this->policy = self::getContainer()->get(Policy::class);
        $this->clock = self::getContainer()->get('clock');
        new SchemaTool($this->em)->createSchema($this->em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        restore_exception_handler();
    }

    public function testSomeoneWhoStaysAwayIsWarnedOnceAndThenLosesTheAccount(): void
    {
        $this->user('Idle', 22);
        $this->user('Active', 20);

        $result = $this->accounts->cleanUp();
        self::assertSame([1, 0, 0], [$result->warned, $result->closed, $result->failed]);
        self::assertSame(['warn Idle until 2026-02-07'], $this->policy->log);
        self::assertEquals($this->clock->now(), $this->find('Idle')->getInactivityWarnedAt());

        $this->clock->modify('+6 days 23 hours');
        $this->user('Active', 0);
        $this->accounts->cleanUp();
        self::assertNull($this->find('Idle')->deletedAt);

        $this->clock->modify('+1 hour');
        self::assertSame(1, $this->accounts->cleanUp()->closed);
        self::assertNotNull($this->find('Idle')->deletedAt);
        self::assertSame(['warn Idle until 2026-02-07', 'close Idle'], $this->policy->log);

        self::assertSame(0, $this->accounts->cleanUp()->closed);
    }

    public function testComingBackTakesTheWarningBack(): void
    {
        $user = $this->user('Back', 25, warned: 6);

        $this->visit($user);
        $user = $this->find('Back');
        self::assertEquals($this->clock->now(), $user->getLastActiveAt());
        self::assertNull($user->getInactivityWarnedAt());

        $this->clock->modify('+8 days');
        $this->accounts->cleanUp();
        self::assertSame([], $this->policy->log);
    }

    public function testAccountsFromBeforeTrackingStartTheirTimeToday(): void
    {
        $this->user('Old', null);

        $this->accounts->cleanUp();
        self::assertSame([], $this->policy->log);
        self::assertEquals($this->clock->now(), $this->find('Old')->getLastActiveAt());

        $this->clock->modify('+22 days');
        self::assertSame(1, $this->accounts->cleanUp()->warned);
    }

    public function testExemptAccountsAreLeftAloneAndGetANewWarningLater(): void
    {
        $banned = $this->user('Banned', 60, warned: 30);
        $banned->bannedAt = $this->clock->now()->modify('-30 days');
        $banned->bannedUntil = $this->clock->now()->modify('+1 day');
        $this->em->flush();

        $this->accounts->cleanUp();
        self::assertSame([], $this->policy->log);
        self::assertNull($this->find('Banned')->getInactivityWarnedAt());

        $this->clock->modify('+1 day');
        $this->accounts->cleanUp();
        self::assertSame(['warn Banned until 2026-02-08'], $this->policy->log);
    }

    public function testTheUsualExemptionsAreAdminsClosedAccountsAndTemporaryBans(): void
    {
        $this->user('Admin', 60)->roles = ['ROLE_EDITOR', 'ROLE_ADMIN'];
        $this->user('Closed', 60)->deletedAt = $this->clock->now();
        $this->user('Editor', 50)->roles = ['ROLE_EDITOR'];
        // Never signs in again, so nothing to wait for.
        $this->user('Banned for good', 40)->bannedAt = $this->clock->now();
        $this->em->flush();

        $this->accounts->cleanUp();
        self::assertSame(['warn Editor until 2026-02-07', 'warn Banned for good until 2026-02-07'], $this->policy->log);
    }

    public function testARunHandlesTheLongestAwayFirstAndNoMoreThanABatch(): void
    {
        foreach (['C' => 23, 'A' => 40, 'B' => 30] as $name => $days) {
            $this->user($name, $days);
        }

        $this->accounts->cleanUp();
        self::assertSame(['warn A until 2026-02-07', 'warn B until 2026-02-07'], $this->policy->log);
        self::assertSame(1, $this->accounts->cleanUp()->warned);
    }

    public function testAWarningThatCouldNotBeSentDoesNotCount(): void
    {
        $this->user('Unlucky', 40);
        $this->user('Next', 30);
        $this->policy->failFor = 'warn Unlucky';

        $result = $this->accounts->cleanUp();
        self::assertSame([1, 1], [$result->warned, $result->failed]);
        self::assertNull($this->find('Unlucky')->getInactivityWarnedAt());
        self::assertNotNull($this->find('Next')->getInactivityWarnedAt());
    }

    public function testOneAccountThatCannotBeClosedDoesNotStopTheOthers(): void
    {
        $this->user('Stuck', 60, warned: 20);
        $this->user('Next', 50, warned: 20);
        $this->policy->failFor = 'close Stuck';

        $result = $this->accounts->cleanUp();
        self::assertSame([1, 1], [$result->closed, $result->failed]);
        self::assertNull($this->find('Stuck')->deletedAt);
        self::assertNotNull($this->find('Next')->deletedAt);
    }

    public function testSomeoneWhoComesBackDuringTheRunIsKept(): void
    {
        $this->user('First', 60, warned: 20);
        $second = $this->user('Second', 50, warned: 20);
        $this->policy->during = fn () => $this->accounts->seen($second);

        self::assertSame(1, $this->accounts->cleanUp()->closed);
        self::assertNull($this->find('Second')->deletedAt);
    }

    public function testAWarningForSomeoneWhoJustCameBackIsNotKept(): void
    {
        $this->user('Quick', 30);
        $this->policy->during = fn (User $user) => $this->accounts->seen($user);

        $this->accounts->cleanUp();
        self::assertNull($this->find('Quick')->getInactivityWarnedAt());
    }

    public function testActivityIsWrittenAtMostOncePerInterval(): void
    {
        $user = $this->user('Busy', 0);
        $before = $user->getLastActiveAt();

        $this->clock->modify('+14 minutes');
        $this->visit($user);
        self::assertEquals($before, $this->find('Busy')->getLastActiveAt());

        $this->clock->modify('+1 minute');
        $this->visit($this->find('Busy'));
        self::assertEquals($this->clock->now(), $this->find('Busy')->getLastActiveAt());
    }

    public function testAnImpersonatedUserAndAVisitorAreNotActive(): void
    {
        $user = $this->user('Watched', 10);
        $before = $user->getLastActiveAt();
        $admin = new UsernamePasswordToken($this->user('Admin', 0), 'main');

        self::getContainer()->get('security.token_storage')->setToken(new SwitchUserToken($user, 'main', [], $admin));
        self::$kernel->handle(Request::create('/'));
        self::getContainer()->get('security.token_storage')->setToken(null);
        self::$kernel->handle(Request::create('/'));

        self::assertEquals($before, $this->find('Watched')->getLastActiveAt());
    }

    public function testTheScheduledMessageRunsTheCleanUp(): void
    {
        $this->user('Idle', 22);

        self::getContainer()->get('messenger.default_bus')->dispatch(new CleanUpInactiveAccounts());

        self::assertSame(['warn Idle until 2026-02-07'], $this->policy->log);
        self::assertSame(['21 days', '7 days'], [$this->accounts->warnAfter(), $this->accounts->gracePeriod()]);
    }

    /** @param array<string, mixed> $config */
    #[DataProvider('mistakes')]
    public function testMistakesInTheConfigurationAreRefused(array $config, string $exception): void
    {
        $extension = new StijnhauInactiveAccountBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $this->expectException($exception);
        $extension->load([$config + ['user_class' => User::class, 'policy' => Policy::class]], new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'test', 'kernel.build_dir' => sys_get_temp_dir(), 'kernel.project_dir' => __DIR__,
        ])));
    }

    /** @return iterable<string, array{array<string, mixed>, class-string<\Throwable>}> */
    public static function mistakes(): iterable
    {
        yield 'no time at all' => [['warn_after' => '0 days'], InvalidConfigurationException::class];
        yield 'negative' => [['grace_period' => '-3 days'], InvalidConfigurationException::class];
        yield 'nonsense' => [['grace_period' => 'a while'], InvalidConfigurationException::class];
        yield 'not such a user' => [['user_class' => \stdClass::class], \InvalidArgumentException::class];
    }

    private function user(string $name, ?int $idleDays, ?int $warned = null): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['name' => $name]) ?? new User($name);
        $set = \Closure::bind(static function (?\DateTimeImmutable $active, ?\DateTimeImmutable $warnedAt) use ($user): void {
            $user->lastActiveAt = $active;
            $user->inactivityWarnedAt = $warnedAt;
        }, null, User::class);
        $set(null === $idleDays ? null : $this->clock->now()->modify("-$idleDays days"), null === $warned ? null : $this->clock->now()->modify("-$warned days"));
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function find(string $name): User
    {
        $this->em->clear();

        return $this->em->getRepository(User::class)->findOneBy(['name' => $name]) ?? self::fail("No $name.");
    }

    private function visit(User $user): void
    {
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        self::assertSame('ok', self::$kernel->handle(Request::create('/'))->getContent());
    }
}
