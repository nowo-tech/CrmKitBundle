<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\CrmKitBundle\Domain\Port\CrmActorAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\AllowAllCrmKitAccessChecker;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitAccessCheckerInterface;
use Nowo\CrmKitBundle\Infrastructure\Symfony\Security\CrmKitForecastAccessCheckerInterface;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

use function class_exists;
use function interface_exists;
use function is_a;
use function is_array;
use function is_string;
use function method_exists;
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
        $this->forecastFallback($container, is_string($checker) ? $checker : '');
    }

    /**
     * 0.17.0 (B-1): with `security.forecast_fallback: manage` and a host area checker that does not implement
     * {@see CrmKitForecastAccessCheckerInterface}, the forecast permissions follow `manage`: the build logs a warning
     * naming the checker class.
     */
    private function forecastFallback(ContainerBuilder $container, string $areas): void
    {
        $p = ServiceDefinitions::P;
        if ($areas === '' || !$container->hasParameter($p . 'security.forecast_fallback') || $container->getParameter($p . 'security.forecast_fallback') !== 'manage') {
            return;
        }
        $class = $this->classOf($container, $areas) ?? $areas;
        if (!is_a($class, CrmKitForecastAccessCheckerInterface::class, true)) {
            $container->log($this, sprintf('nowo_crm_kit.security.forecast_fallback: manage — the area checker %s does not implement %s, so forecast_view, forecast_view_team and goals_manage follow manage (CRM managers).', $class, CrmKitForecastAccessCheckerInterface::class));
        }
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
            if ($class === null && $container->has($actor)) {
                // Audit ZET-I2: a factory or child definition whose class cannot be told at build time.
                throw new InvalidConfigurationException(sprintf('nowo_crm_kit.security.actor_access_checker: the class of the service "%s" cannot be resolved; set `class:` on its definition (a class implementing %s).', $actor, CrmActorAccessCheckerInterface::class));
            }
            if ($class !== null && !is_a($class, CrmActorAccessCheckerInterface::class, true)) {
                throw new InvalidConfigurationException(sprintf('nowo_crm_kit.security.actor_access_checker: the service "%s" (%s) must implement %s.', $actor, $class, CrmActorAccessCheckerInterface::class));
            }
            $container->setAlias($p . 'actor_access_checker', $actor);
        } elseif ($areas !== '' && is_a((string) $this->classOf($container, $areas), CrmActorAccessCheckerInterface::class, true)) {
            $container->setAlias($p . 'actor_access_checker', $areas);
        }
    }

    /**
     * The resolved class of a defined service, or null when it is not (yet) known (audit ZET-I2): its class, else the
     * class of its parent definitions, else the class its factory method declares it returns, else its id when that
     * is a class or an interface.
     */
    private function classOf(ContainerBuilder $container, string $id, int $depth = 0): ?string
    {
        if (!$container->has($id) || $depth > 10) {
            return null;
        }
        $definition = $container->findDefinition($id);
        $class      = $this->resolved($container, $definition->getClass());
        while ($class === null && $definition instanceof ChildDefinition) {
            $definition = $container->findDefinition($definition->getParent());
            $class      = $this->resolved($container, $definition->getClass());
        }
        $factory = $definition->getFactory();
        if ($class === null && is_array($factory) && is_string($factory[1] ?? null)) {
            $owner = $factory[0] instanceof Reference ? $this->classOf($container, (string) $factory[0], $depth + 1) : $this->resolved($container, $factory[0]);
            if ($owner !== null && method_exists($owner, $factory[1])) {
                $method = new ReflectionMethod($owner, $factory[1]);
                $type   = $method->getReturnType();
                $class  = $type instanceof ReflectionNamedType && !$type->isBuiltin() ? $type->getName() : null;
                $class  = $class === 'self' || $class === 'static' ? $method->getDeclaringClass()->getName() : $class;
            }
        }

        return $class ?? (class_exists($id) || interface_exists($id) ? $id : null);
    }

    /**
     * A class name with its parameters resolved, or null.
     */
    private function resolved(ContainerBuilder $container, mixed $class): ?string
    {
        $class = is_string($class) ? $container->getParameterBag()->resolveValue($class) : null;

        return is_string($class) && $class !== '' ? $class : null;
    }
}
