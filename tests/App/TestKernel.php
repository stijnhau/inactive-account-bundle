<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle\Tests\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Stijnhau\InactiveAccountBundle\InactiveAccounts;
use Stijnhau\InactiveAccountBundle\StijnhauInactiveAccountBundle;
use Stijnhau\InactiveAccountBundle\Tests\App\Entity\User;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/** Warns after 21 days, closes 7 days later, two accounts per run. */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new StijnhauInactiveAccountBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/stijnhau_inactive_account_bundle_tests/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/stijnhau_inactive_account_bundle_tests/log';
    }

    public function page(): Response
    {
        return new Response('ok');
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'messenger' => ['transports' => ['sync' => 'sync://']],
        ]);
        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///:memory:'],
            'orm' => ['naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware', 'mappings' => ['TestApp' => [
                'type' => 'attribute',
                'is_bundle' => false,
                'dir' => __DIR__.'/Entity',
                'prefix' => 'Stijnhau\InactiveAccountBundle\Tests\App\Entity',
            ]]],
        ]);
        $container->extension('stijnhau_inactive_account', [
            'user_class' => User::class,
            'policy' => Policy::class,
            'warn_after' => '21 days',
            'grace_period' => '7 days',
            'batch_size' => 2,
        ]);
        $services = $container->services();
        $services->set('logger', \Psr\Log\NullLogger::class);
        $services->set(Policy::class)->autowire()->public();
        $services->set('security.token_storage', TokenStorage::class)->public();
        $services->alias('test.'.InactiveAccounts::class, InactiveAccounts::class)->public();
        $services->set('clock', MockClock::class)->args(['2026-01-31 04:00:00'])->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('page', '/')->controller('kernel::page');
    }
}
