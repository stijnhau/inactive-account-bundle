# Inactive account bundle

For Symfony apps with Doctrine: remembers when users were last active, warns the ones who stay away, and closes the account when they don't come back.

- **Any activity counts**, not only signing in: someone who is remembered for months never signs in again.
- **Nobody loses an account without a warning** that is at least the whole grace period old. Coming back takes the warning back.
- **You decide** who is left alone, what the warning says, and what closing an account means.

It has no pages, emails or texts: those stay yours.

## Installation

```sh
composer require stijnhau/inactive-account-bundle
```

Without Symfony Flex, add `Stijnhau\InactiveAccountBundle\StijnhauInactiveAccountBundle::class => ['all' => true]` to `config/bundles.php`.

Requires PHP 8.4+, Symfony 8.1+ and Doctrine ORM 3.8+.

## Set it up

**1. The user** implements `ActivityUserInterface`; `ActivityTrait` has its two columns. Make a migration after adding it.

```php
class User implements UserInterface, ActivityUserInterface
{
    use ActivityTrait;
```

Users from before that have no last activity. They aren't inactive: their time starts at the first cleanup.

**2. A policy** holds what only your app knows:

```php
/** @implements InactiveAccountPolicyInterface<User> */
final readonly class InactivePlayers implements InactiveAccountPolicyInterface
{
    public function exempt(QueryBuilder $users, \DateTimeImmutable $now): void
    {
        UsualExemptions::apply($users, $now);
        // and what is special about your app:
        $users->andWhere('u.supporter = false');
    }

    public function warn(ActivityUserInterface $user, \DateTimeImmutable $deadline): void
    {
        $this->mailer->send(/* "Sign in before {deadline} to keep your account" */);
    }

    public function close(ActivityUserInterface $user): void
    {
        $this->accountDeletion->erase($user);
    }
}
```

`exempt()` must leave out:

- accounts that are closed already, or `close()` is called again on every run;
- admins, if you don't want to lose one;
- everyone who **can't sign in to stop it**, such as during a temporary ban. Their earlier warning is dropped, so they get a new one, and the full grace period, when the ban is over.

`UsualExemptions::apply()` does all three, for a user with the fields `deletedAt`, `roles` (JSON), `bannedAt` and `bannedUntil`, as [stijnhau/account-data-bundle](https://github.com/stijnhau/account-data-bundle) and [stijnhau/moderation-bundle](https://github.com/stijnhau/moderation-bundle) have them. It leaves out `ROLE_ADMIN` unless you name another role, and not a permanent ban (`bannedAt` without `bannedUntil`): that account would be kept forever. With other fields, write the conditions yourself.

To erase the personal data when closing an account, see [stijnhau/account-data-bundle](https://github.com/stijnhau/account-data-bundle).

**3. Configuration**

```yaml
# config/packages/stijnhau_inactive_account.yaml
stijnhau_inactive_account:
    user_class: App\Entity\User
    policy: App\Account\InactivePlayers
    warn_after: 180 days      # without activity (default)
    grace_period: 30 days     # between the warning and closing the account (default)
    batch_size: 200           # at most this many warned, and closed, per run (default)
    tracking:
        interval: 900         # seconds between two writes for one user (default)
        priority: -15         # of the kernel.request listener (default)
```

**4. Run it daily**, with Symfony Scheduler for instance:

```php
RecurringMessage::cron('0 4 * * *', new CleanUpInactiveAccounts())
```

or call `InactiveAccounts::cleanUp()`, which returns how many were warned, closed and failed. One that fails is logged and tried again on the next run; it doesn't stop the others.

## Good to know

- An admin who impersonates a user, and a login still waiting for its second factor (scheb/2fa), don't count as activity.
- The listener has to run after whatever turns users away (bans, for instance), or a banned user stays active by trying. Set `tracking.priority` below that.
- Activity that isn't a request with a signed-in user, such as an API with its own tokens, can call `InactiveAccounts::seen($user)`.
- Tell your users: say in your privacy policy how long you keep an account nobody uses.

## License

MIT
