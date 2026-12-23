<?php

declare(strict_types=1);

namespace Stijnhau\InactiveAccountBundle;

use Stijnhau\InactiveAccountBundle\EventListener\ActivityListener;
use Stijnhau\InactiveAccountBundle\Messenger\CleanUpInactiveAccounts;
use Stijnhau\InactiveAccountBundle\Messenger\CleanUpInactiveAccountsHandler;
use Stijnhau\InactiveAccountBundle\Model\ActivityUserInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\MessageBusInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * stijnhau_inactive_account:
 *     user_class: App\Entity\User                 # implements ActivityUserInterface
 *     policy: App\Account\InactivePlayers         # implements InactiveAccountPolicyInterface
 *     warn_after: 180 days                        # without activity
 *     grace_period: 30 days                       # between the warning and closing the account
 *     batch_size: 200                             # at most this many warned, and closed, per run
 *     tracking:
 *         interval: 900                           # seconds between two writes for one user
 *         priority: -15                           # kernel.request, after the firewall and what turns users away
 */
final class StijnhauInactiveAccountBundle extends AbstractBundle
{
    protected string $extensionAlias = 'stijnhau_inactive_account';

    public function configure(DefinitionConfigurator $definition): void
    {
        // A mistake here closes accounts, so "0 days" and "-3 days" are refused too.
        $isPeriod = static function (mixed $value): bool {
            try {
                $now = new \DateTimeImmutable();

                return \is_string($value) && $now->modify('-'.$value) < $now && $now->modify('+'.$value) > $now;
            } catch (\DateMalformedStringException) {
                return false;
            }
        };

        $definition->rootNode()
            ->children()
                ->scalarNode('user_class')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('policy')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('warn_after')->defaultValue('180 days')
                    ->validate()->ifFalse($isPeriod)->thenInvalid('%s is not a period such as "180 days".')->end()
                ->end()
                ->scalarNode('grace_period')->defaultValue('30 days')
                    ->validate()->ifFalse($isPeriod)->thenInvalid('%s is not a period such as "30 days".')->end()
                ->end()
                ->integerNode('batch_size')->defaultValue(200)->min(1)->end()
                ->arrayNode('tracking')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('interval')->defaultValue(900)->min(0)->end()
                        ->integerNode('priority')->defaultValue(-15)->end()
                    ->end()
                ->end()
            ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (class_exists($config['user_class']) && !is_subclass_of($config['user_class'], ActivityUserInterface::class)) {
            throw new \InvalidArgumentException(\sprintf('stijnhau_inactive_account.user_class (%s) must implement %s.', $config['user_class'], ActivityUserInterface::class));
        }

        $services = $container->services()->defaults()->private();

        $services->set(InactiveAccounts::class)
            ->args([
                service('doctrine'),
                service('doctrine.orm.entity_manager'),
                service($config['policy']),
                service('clock'),
                service('logger')->nullOnInvalid(),
                $config['user_class'],
                $config['warn_after'],
                $config['grace_period'],
                $config['batch_size'],
            ])
            ->tag('monolog.logger', ['channel' => 'inactive_accounts']);

        $services->set(ActivityListener::class)
            ->args([service('security.token_storage'), service(InactiveAccounts::class), service('clock'), $config['tracking']['interval']])
            ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'priority' => $config['tracking']['priority']]);

        if (interface_exists(MessageBusInterface::class)) {
            $services->set(CleanUpInactiveAccountsHandler::class)
                ->args([service(InactiveAccounts::class)])
                ->tag('messenger.message_handler', ['handles' => CleanUpInactiveAccounts::class]);
        }
    }
}
