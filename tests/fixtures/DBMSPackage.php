<?php

namespace fixtures\dbms;

use dbms\interfaces\IAdapterFactory;
use dbms\interfaces\IConnectionConfiguration;
use dbms\interfaces\IDatabaseAdapter;
use dbms\interfaces\IDBMSCache;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISortingOrder;
use dbms\interfaces\ISourcesList;
use dbms\provider\mariadb\IMariaDbAdapterFactory;
use dbms\provider\postgresql\IPostgreSqlAdapterFactory;
use dbms\provider\sqlite\ISqliteAdapterFactory;
use dbms\query\Filter;
use LogicException;
use service\interfaces\IServiceBindingsProvider;
use service\ServiceProviderBase;

final class PackageServices extends ServiceProviderBase implements IServiceBindingsProvider
{
    public static ?\Closure $disableHook = null;
    public static ?\Closure $uninstallHook = null;

    public static function getName(): string { return 'test.dbms'; }
    public static function getNamespace(): string { return self::class; }
    public static function getReplaceNamespace(): string { return self::class; }

    public function onDisable(): void { self::$disableHook?->__invoke(); }
    public function onUninstall(): void { self::$uninstallHook?->__invoke(); }

    public static function getServiceBindings(): array
    {
        return [
            IAdapterFactory::class => DocumentFactory::class,
            IFilter::class => PackageFilter::class,
            ISortingOrder::class => PackageSortingOrder::class,
        ];
    }
}

final class PackageFilter extends Filter {}

final class PackageConfigurationServices extends ServiceProviderBase implements IServiceBindingsProvider
{
    public static ?\Closure $disableHook = null;
    public static ?\Closure $uninstallHook = null;

    public static function getName(): string { return 'test.dbms.configuration'; }
    public static function getNamespace(): string { return self::class; }
    public static function getReplaceNamespace(): string { return self::class; }
    public function onDisable(): void { self::$disableHook?->__invoke(); }
    public function onUninstall(): void { self::$uninstallHook?->__invoke(); }
    public static function getServiceBindings(): array
    {
        return [IConnectionConfiguration::class => PackageConnectionConfiguration::class];
    }
}

final class PackageConnectionConfiguration implements IConnectionConfiguration
{
    public function connections(): array
    {
        return ['package' => ['options' => ['path' => ':memory:']]];
    }
}

final class PackageSortingOrder implements ISortingOrder
{
    private function __construct(private readonly string $direction) {}

    public static function ascending(): static { return new self('forward'); }
    public static function descending(): static { return new self('backward'); }
    public function isDescending(): bool { return $this->direction === 'backward'; }
}

class DocumentFactory implements IAdapterFactory
{
    public function connect(array $options, IServiceResolver $services, ISourcesList $sources): IDatabaseAdapter
    {
        return new DocumentAdapter();
    }
}

final class RoutingFactory extends DocumentFactory implements IMariaDbAdapterFactory, IPostgreSqlAdapterFactory, ISqliteAdapterFactory {}

/** In-memory adapter for the operations used by the shared integration test. */
final class DocumentAdapter implements IDatabaseAdapter
{
    private array $documents = [];

    public function read(IQuery $query): array
    {
        $rows = array_map(static fn(array $document): array => [$query->source => $document], $this->documents[$query->source] ?? []);
        foreach ($query->joins as $join) {
            $joined = [];
            foreach ($rows as $row) {
                $local = self::value($row, $join['localField'], $query->source);
                $matches = [];
                foreach ($this->documents[$join['source']] ?? [] as $document) {
                    if ($local !== null && $local === ($document[$join['sourceField']] ?? null)) {
                        $matches[] = $row + [$join['source'] => $document];
                    }
                }
                if ($matches === [] && $join['left']) {
                    $matches[] = $row;
                }
                array_push($joined, ...$matches);
            }
            $rows = $joined;
        }
        if ($query->filter !== null) {
            $rows = array_filter($rows, fn(array $row): bool => self::matches($row, $query->filter, $query->source) === true);
        }
        if ($query->order !== []) {
            usort($rows, static function (array $left, array $right) use ($query): int {
                foreach ($query->order as $field => $direction) {
                    $a = self::value($left, $field, $query->source);
                    $b = self::value($right, $field, $query->source);
                    if ($a === $b) {
                        continue;
                    }
                    if ($a === null || $b === null) {
                        return $a === null ? 1 : -1;
                    }
                    $comparison = is_string($a) && is_string($b) ? strcmp($a, $b) : $a <=> $b;
                    if ($comparison !== 0) {
                        return $direction->isDescending() ? -$comparison : $comparison;
                    }
                }
                return 0;
            });
        }

        $result = [];
        foreach (array_slice($rows, $query->offset, $query->limit) as $row) {
            $projected = [];
            foreach ($query->fields as $alias => $reference) {
                $projected[$alias] = self::value($row, $reference, $query->source);
            }
            $result[] = $query->fields === [] ? $row[$query->source] : $projected;
        }
        return $result;
    }

    public function insert(string $source, array $data): int|string|null
    {
        $this->documents[$source][] = $data;
        return $data['id'] ?? null;
    }

    public function update(IQuery $query, array $data): void
    {
        throw new LogicException('Update is outside the test fixture.');
    }

    public function delete(IQuery $query): void
    {
        throw new LogicException('Delete is outside the test fixture.');
    }

    private static function value(array $row, string $field, string $source): mixed
    {
        $parts = explode('.', $field, 2);
        [$source, $field] = count($parts) === 2 ? $parts : [$source, $parts[0]];
        return $row[$source][$field] ?? null;
    }

    private static function matches(array $row, IFilter $filter, string $source): ?bool
    {
        switch ($filter->operator) {
            case IFilter::NOT:
                $match = self::matches($row, $filter->children[0], $source);
                return $match === null ? null : !$match;
            case IFilter::ALL:
            case IFilter::ANY:
                $decisive = $filter->operator === IFilter::ANY;
                $unknown = false;
                foreach ($filter->children as $child) {
                    $match = self::matches($row, $child, $source);
                    if ($match === $decisive) {
                        return $decisive;
                    }
                    $unknown = $unknown || $match === null;
                }
                return $unknown ? null : !$decisive;
            case IFilter::IS_NULL:
                return self::value($row, $filter->field, $source) === null;
            case IFilter::EQUAL:
                $value = self::value($row, $filter->field, $source);
                return $value === null ? null : $value === $filter->values[0];
            default:
                throw new LogicException('Unsupported filter in test adapter.');
        }
    }
}

final class TestDBMSCache implements IDBMSCache
{
    private array $entries = [];

    public function get(IQuery $query): ?array { return $this->entries[serialize($query)] ?? null; }
    public function set(IQuery $query, array $records): void { $this->entries[serialize($query)] = $records; }
    public function clear(): void { $this->entries = []; }
}
