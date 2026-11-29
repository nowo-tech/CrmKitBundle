<?php

declare(strict_types=1);

namespace Nowo\CrmKitBundle\Infrastructure\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Nowo\CrmKitBundle\Application\Catalog\Port\CatalogStoreInterface;
use Nowo\CrmKitBundle\Domain\Enum\DealStatus;
use Nowo\CrmKitBundle\Domain\Model\Catalog\DealTotals;
use Nowo\CrmKitBundle\Domain\Model\Catalog\FunnelAmountSource;
use Nowo\CrmKitBundle\Domain\Model\Catalog\LineItem;
use Nowo\CrmKitBundle\Domain\Model\Catalog\Product;
use Nowo\CrmKitBundle\Domain\Model\Pipeline\Deal;
use Nowo\CrmKitBundle\Domain\Value\TenantRef;

use function is_array;
use function is_string;
use function max;
use function method_exists;
use function str_replace;

/**
 * {@see CatalogStoreInterface} on the bundle's entity manager (0.14.0). Every query names the tenant, and every result
 * is re-checked with `===` against it (REQ-SEC-006 rule 2). The line item reads refresh the managed rows, so a read
 * after the deal's lock sees what a racing writer committed. Stateless: the entity manager comes from the runner on
 * every call.
 *
 * @internal
 */
final readonly class DoctrineCatalogStore implements CatalogStoreInterface
{
    /**
     * Wires the runner.
     */
    public function __construct(private DoctrineTransactionRunner $runner)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function product(TenantRef $tenant, string $id, bool $lock = false): ?Product
    {
        return $this->one(Product::class, $tenant, $id, $lock);
    }

    /**
     * {@inheritDoc}
     */
    public function productBySku(TenantRef $tenant, string $sku): ?Product
    {
        $rows = $this->em()->createQueryBuilder()->select('p')->from(Product::class, 'p')
            ->where('p.tenantId = :tenant')->andWhere('p.sku = :sku')
            ->setParameter('tenant', $tenant->value)->setParameter('sku', $sku)->getQuery()->getResult();
        foreach ($this->exact($rows, Product::class, $tenant) as $product) {
            if ($product->getSku() === $sku) {
                return $product;
            }
        }

        return null;
    }

    /**
     * {@inheritDoc}
     */
    public function products(TenantRef $tenant, ?string $text, bool $withArchived, ?array $after, int $limit): array
    {
        $qb = $this->productQuery($tenant, $text, $withArchived)->select('p')->orderBy('p.name')->addOrderBy('p.id');
        if ($after !== null) {
            $qb->andWhere('(p.name > :after OR (p.name = :after AND p.id > :afterId))')->setParameter('after', $after['v'])->setParameter('afterId', $after['id']); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }

        return $this->exact($qb->setMaxResults($limit + 1)->getQuery()->getResult(), Product::class, $tenant); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
    }

    /**
     * {@inheritDoc}
     */
    public function productPage(TenantRef $tenant, ?string $text, bool $withArchived, int $offset, int $limit): array
    {
        $total = (int) $this->productQuery($tenant, $text, $withArchived)->select('COUNT(p.id)')->getQuery()->getSingleScalarResult();
        $rows  = $this->productQuery($tenant, $text, $withArchived)->select('p')->orderBy('p.name')->addOrderBy('p.id')
            ->setFirstResult(max(0, $offset))->setMaxResults($limit)->getQuery()->getResult();

        return ['rows' => $this->exact($rows, Product::class, $tenant), 'total' => $total];
    }

    /**
     * The tenant's products matching the filters (no select, no order).
     */
    private function productQuery(TenantRef $tenant, ?string $text, bool $withArchived): QueryBuilder
    {
        $qb = $this->em()->createQueryBuilder()->from(Product::class, 'p')
            ->where('p.tenantId = :tenant')->setParameter('tenant', $tenant->value);
        if (!$withArchived) {
            $qb->andWhere('p.archived = :archived')->setParameter('archived', false); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }
        if ($text !== null) {
            $qb->andWhere("(LOWER(p.name) LIKE LOWER(:q) ESCAPE '!' OR LOWER(p.sku) LIKE LOWER(:q) ESCAPE '!')")->setParameter('q', '%' . $this->escapeLike($text) . '%'); // @igor-ignore - persistence or I/O call on a stateless collaborator; nothing is kept on the service
        }

        return $qb;
    }

    /**
     * {@inheritDoc}
     */
    public function productsById(TenantRef $tenant, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->em()->createQueryBuilder()->select('p')->from(Product::class, 'p')
            ->where('p.tenantId = :tenant')->andWhere('p.id IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('ids', $ids, ArrayParameterType::STRING)->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, Product::class, $tenant) as $product) {
            $kept[$product->getId()] = $product;
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function lineItems(TenantRef $tenant, string $dealId): array
    {
        $rows = $this->em()->createQueryBuilder()->select('l')->from(LineItem::class, 'l')
            ->where('l.tenantId = :tenant')->andWhere('l.dealId = :deal')
            ->setParameter('tenant', $tenant->value)->setParameter('deal', $dealId)
            ->orderBy('l.position')->addOrderBy('l.id')->setMaxResults(self::MAX_ITEMS)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $kept = [];
        foreach ($this->exact($rows, LineItem::class, $tenant) as $item) {
            if ($item->getDealId() === $dealId) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function lineItem(TenantRef $tenant, string $id): ?LineItem
    {
        return $this->one(LineItem::class, $tenant, $id);
    }

    /**
     * {@inheritDoc}
     */
    public function totals(TenantRef $tenant, string $dealId): ?DealTotals
    {
        return $this->one(DealTotals::class, $tenant, $dealId);
    }

    /**
     * {@inheritDoc}
     */
    public function totalsOf(TenantRef $tenant, array $dealIds): array
    {
        $rows = $dealIds === [] ? [] : $this->em()->createQueryBuilder()->select('t')->from(DealTotals::class, 't')
            ->where('t.tenantId = :tenant')->andWhere('t.id IN (:ids)')
            ->setParameter('tenant', $tenant->value)->setParameter('ids', $dealIds, ArrayParameterType::STRING)->getQuery()->getResult();
        $kept = [];
        foreach ($this->exact($rows, DealTotals::class, $tenant) as $totals) {
            $kept[$totals->getId()] = $totals;
        }

        return $kept;
    }

    /**
     * {@inheritDoc}
     */
    public function amountSource(TenantRef $tenant, string $funnelId, bool $lock = false): ?FunnelAmountSource
    {
        return $this->one(FunnelAmountSource::class, $tenant, $funnelId, $lock);
    }

    /**
     * {@inheritDoc}
     */
    public function dealsWithItems(TenantRef $tenant, string $funnelId, ?string $afterId, int $limit): array
    {
        $connection = $this->em()->getConnection();
        $rows       = $connection->fetchAllAssociative(
            $connection->getDatabasePlatform()->modifyLimitQuery(
                'SELECT d.id AS id, d.tenant_id AS tenant FROM ' . $this->table(Deal::class) . ' d INNER JOIN ' . $this->table(DealTotals::class) . ' t ON t.id = d.id AND t.tenant_id = d.tenant_id'
                . ' WHERE d.tenant_id = ? AND d.funnel_id = ? AND d.status <> ? AND t.item_count > 0 AND d.id > ? ORDER BY d.id',
                $limit,
            ),
            [$tenant->value, $funnelId, DealStatus::Trashed->value, $afterId ?? ''],
        );
        $ids = [];
        foreach ($rows as $row) {
            if (is_string($row['id']) && $row['tenant'] === $tenant->value) {
                $ids[] = $row['id'];
            }
        }

        return $ids;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteDealRows(TenantRef $tenant, string $dealId): int
    {
        $connection = $this->em()->getConnection();
        $deleted    = (int) $connection->executeStatement('DELETE FROM ' . $this->table(LineItem::class) . ' WHERE tenant_id = ? AND deal_id = ?', [$tenant->value, $dealId]);

        return $deleted + (int) $connection->executeStatement('DELETE FROM ' . $this->table(DealTotals::class) . ' WHERE tenant_id = ? AND id = ?', [$tenant->value, $dealId]);
    }

    /**
     * One tenant row by id, optionally locked `FOR UPDATE` (refreshed).
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function one(string $class, TenantRef $tenant, string $id, bool $lock = false): ?object
    {
        if ($lock) {
            $rows = $this->em()->createQueryBuilder()->select('x')->from($class, 'x')->where('x.id = :id')->andWhere('x.tenantId = :tenant')
                ->setParameter('id', $id)->setParameter('tenant', $tenant->value)
                ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true)->getResult();
            $row = $this->exact($rows, $class, $tenant)[0] ?? null;
        } else {
            $row = $this->em()->find($class, $id);
        }
        if (!$row instanceof $class || !method_exists($row, 'getTenantId') || !method_exists($row, 'getId') || $row->getTenantId() !== $tenant->value || $row->getId() !== $id) {
            return null;
        }

        return $row;
    }

    /**
     * The rows of the class whose tenant matches byte for byte.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function exact(mixed $rows, string $class, TenantRef $tenant): array
    {
        $kept = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ($row instanceof $class && method_exists($row, 'getTenantId') && $row->getTenantId() === $tenant->value) {
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * A LIKE operand with `!` as the escape character.
     */
    private function escapeLike(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    /**
     * The (prefixed) table of an entity.
     *
     * @param class-string $class
     */
    private function table(string $class): string
    {
        return $this->em()->getClassMetadata($class)->getTableName();
    }

    private function em(): EntityManagerInterface
    {
        return $this->runner->manager();
    }
}
