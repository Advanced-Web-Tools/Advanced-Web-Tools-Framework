<?php

namespace dbms;

use dbms\exceptions\ProviderException;
use dbms\field\FieldDefault;
use dbms\field\FieldDefinition;
use dbms\interfaces\IAdapterFactory;
use dbms\interfaces\IConnection;
use dbms\interfaces\IConnectionConfiguration;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\IDatabaseQueryBuilder;
use dbms\interfaces\IDBMS;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IFilter;
use dbms\interfaces\IQuery;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISortingOrder;
use dbms\interfaces\ISourceBlueprint;
use dbms\interfaces\ISourceDefinition;
use dbms\interfaces\ISourceManager;
use dbms\interfaces\ISourcesList;
use dbms\provider\mariadb\IMariaDbAdapterFactory;
use dbms\provider\mariadb\MariaDbAdapterFactory;
use dbms\provider\postgresql\IPostgreSqlAdapterFactory;
use dbms\provider\postgresql\PostgreSqlAdapterFactory;
use dbms\provider\sql\ISqlAdapter;
use dbms\provider\sql\ISqlCompiler;
use dbms\provider\sql\SqlAdapter;
use dbms\provider\sql\SqlAdapterFactory;
use dbms\provider\sql\SqlCompiler;
use dbms\provider\sqlite\ISqliteAdapterFactory;
use dbms\provider\sqlite\SqliteAdapterFactory;
use dbms\query\Filter;
use dbms\query\Query;
use dbms\query\QueryBuilder;
use dbms\query\SortingOrder;
use dbms\source\SourceBlueprint;
use dbms\source\SourceDefinition;
use dbms\source\SourceManager;
use dbms\source\SourcesList;
use LogicException;
use service\ServiceRepository;

class DBMS implements IDBMS
{
    private const array DEFAULTS = [
        IDBMS::class => self::class,
        IConnection::class => Connection::class,
        IConnectionConfiguration::class => AwtConnectionConfiguration::class,
        IDatabaseConnection::class => DatabaseConnection::class,
        IDatabaseQueryBuilder::class => QueryBuilder::class,
        IQuery::class => Query::class,
        IFilter::class => Filter::class,
        ISortingOrder::class => SortingOrder::class,
        IFieldDefault::class => FieldDefault::class,
        IFieldDefinition::class => FieldDefinition::class,
        ISourceBlueprint::class => SourceBlueprint::class,
        ISourceDefinition::class => SourceDefinition::class,
        ISourceManager::class => SourceManager::class,
        ISourcesList::class => SourcesList::class,
        IAdapterFactory::class => SqlAdapterFactory::class,
        IMariaDbAdapterFactory::class => MariaDbAdapterFactory::class,
        IPostgreSqlAdapterFactory::class => PostgreSqlAdapterFactory::class,
        ISqliteAdapterFactory::class => SqliteAdapterFactory::class,
        ISqlAdapter::class => SqlAdapter::class,
        ISqlCompiler::class => SqlCompiler::class,
        IServiceResolver::class => ServiceResolver::class,
    ];

    private static ?IDBMS $defaultInstance = null;
    private static array $defaultBindings = [];

    /** @var array<string, IDatabaseConnection> */
    private array $opened = [];

    public function __construct(private readonly ?IConnection $connections = null) {}

    /**
     * The configured IConnectionConfiguration supplies the default connections.
     * The default application configuration shares connections within the request.
     * Explicit configurations create their own connection scope.
     *
     * @param array<string, array{options?: array, bindings?: array, sources?: list<ISourceDefinition>}> $connections
     * @param array<class-string, class-string> $bindings Explicit application overrides.
     */
    public static function configure(array $connections = ['default' => []], array $bindings = []): IDBMS
    {
        $automatic = $connections === ['default' => []];
        $sharedDefault = $automatic && $bindings === [];
        try {
            $registered = defined('CONFIG') ? ServiceRepository::getStoredBindings() : [];
        } catch (LogicException $error) {
            throw new ProviderException('Unable to resolve registered DBMS services.', previous: $error);
        }
        $bindings = ServiceResolver::merge(
            self::DEFAULTS,
            $registered,
            $bindings,
        );
        if ($sharedDefault && self::$defaultInstance !== null && self::$defaultBindings === $bindings) {
            return self::$defaultInstance;
        }

        $services = ServiceResolver::create($bindings);
        if ($automatic) {
            $configuration = $services->implementation(IConnectionConfiguration::class);
            $connections = (new $configuration())->connections();
        }
        $connection = $services->implementation(IConnection::class);
        $implementation = $services->implementation(IDBMS::class);
        $dbms = new $implementation(new $connection($connections, $bindings));
        if ($sharedDefault) {
            self::$defaultInstance = $dbms;
            self::$defaultBindings = $bindings;
        }
        return $dbms;
    }

    public function open(string $name = 'default'): IDatabaseConnection
    {
        return $this->opened[$name] ??= $this->connections === null
            ? self::configure()->open($name)
            : $this->connections->open($name);
    }

    public function connection(string $name = 'default'): IDatabaseConnection
    {
        return $this->open($name);
    }
}
