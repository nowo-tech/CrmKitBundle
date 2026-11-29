<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\AllowAllCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function is_a;
use function is_string;
use function sprintf;

/**
 * REQ-UI-002 after every extension is loaded: `security.allow_unauthenticated` is refused in the prod environment and
 * turns resource scoping off (one shared actor); the pages (`ui.enabled`) need SecurityBundle unless it is set; then, without SecurityBundle and without a host area
 * checker, every area is open ({@see AllowAllCrmKitAccessChecker}): no role can be asked. `security.access_checker`
 * points {@see CrmKitAccessCheckerInterface} at the host's service. **(0.16.1)** The explicit-actor checker of job
 * writes as a person ({@see CrmActorAccessCheckerInterface}) is `security.actor_access_checker` (refused at boot when
 * that service does not implement it), else `security.access_checker` when that service implements it, else the
 * application's access checker (which refuses every job write as a person unless it implements it: fail-closed).
 *
 * @internal
 */
final class CrmKitWebUiSecurityPass implements CompilerPassInterface
{
    /**
     * Checks and wires.
     */
    public function process(ContainerBuilder $container): void
    {
        $p       = ServiceDefinitions::P;
        $checker = $container->getParameter($p . 'security.access_checker');
        $allow   = $container->getParameter($p . 'security.allow_unauthenticated') === true;
        $secured = $container->has('security.authorization_checker');
        if ($allow && $container->hasParameter('kernel.environment') && $container->getParameter('kernel.environment') === 'prod') {
            throw new InvalidConfigurationException('nowo_crm_kit.security.allow_unauthenticated is for development and demos only: it is refused when kernel.environment is prod.');
        }
        if ($allow) {
            // One shared actor ("anonymous") for everybody: per-owner scoping would mean nothing.
            $container->setParameter($p . 'security.resource_scoping', false);
        }
        if ($container->getParameter($p . 'ui.enabled') === true && !$secured && !$allow) {
            throw new InvalidConfigurationException('nowo_crm_kit.ui.enabled requires symfony/security-bundle (security.authorization_checker), or set nowo_crm_kit.security.allow_unauthenticated: true (dev/demo only, never in production).');
        }
        if (is_string($checker) && $checker !== '') {
            $container->setAlias(CrmKitAccessCheckerInterface::class, $checker)->setPublic(true);
        } elseif ($allow && !$secured) {
            $container->setAlias(CrmKitAccessCheckerInterface::class, AllowAllCrmKitAccessChecker::class)->setPublic(true);
        }
        $this->actorChecker($container, is_string($checker) ? $checker : '');
    }

    /**
     * Points the explicit-actor checker of job writes (0.16.1) at `security.actor_access_checker`, else at
     * `security.access_checker` when it implements {@see CrmActorAccessCheckerInterface}; otherwise the default alias
     * (the application's access checker) stays.
     */
    private function actorChecker(ContainerBuilder $container, string $areas): void
    {
        $p     = ServiceDefinitions::P;
        $actor = $container->hasParameter($p . 'security.actor_access_checker') ? $container->getParameter($p . 'security.actor_access_checker') : null;
        if (is_string($actor) && $actor !== '') {
            $class = $this->classOf($container, $actor);
            if ($class !== null && !is_a($class, CrmActorAccessCheckerInterface::class, true)) {
                throw new InvalidConfigurationException(sprintf('nowo_crm_kit.security.actor_access_checker: the service "%s" (%s) must implement %s.', $actor, $class, CrmActorAccessCheckerInterface::class));
            }
            $container->setAlias($p . 'actor_access_checker', $actor);
        } elseif ($areas !== '' && is_a((string) $this->classOf($container, $areas), CrmActorAccessCheckerInterface::class, true)) {
            $container->setAlias($p . 'actor_access_checker', $areas);
        }
    }

    /**
     * The resolved class of a defined service, or null when it is not (yet) known.
     */
    private function classOf(ContainerBuilder $container, string $id): ?string
    {
        if (!$container->has($id)) {
            return null;
        }
        $class = $container->getParameterBag()->resolveValue($container->findDefinition($id)->getClass() ?? $id);

        return is_string($class) && $class !== '' ? $class : null;
    }
}
