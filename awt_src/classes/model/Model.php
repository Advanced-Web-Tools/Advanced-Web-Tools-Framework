<?php

namespace model;

use dbms\facade\DataBase;
use dbms\facade\Field;
use dbms\interfaces\IFieldDefault;
use dbms\interfaces\IFieldDefinition;
use dbms\interfaces\IIdentityField;
use dbms\interfaces\ISchemaEditor;
use dbms\interfaces\ISourceManager;
use helpers\StringHelper;
use InvalidArgumentException;
use JsonException;
use LogicException;
use model\interfaces\IModel;
use PropertyHookType;
use ReflectionClass;
use ReflectionProperty;

class Model implements IModel
{
    private const array INTERNAL_PROPERTIES = [
        'db', 'recordSelector', 'source', 'selectorField', 'selectorValue',
        'dynamicProperties', 'protectedProperties', 'fillableProperties',
        'hiddenProperties', 'blacklistedProperties',
    ];
    private const array TIMESTAMP_FIELDS = ['creation_date', 'modification_date'];

    protected DataBase $db;
    private int|string|null $recordSelector = null;

    public string $source {
        get {
            return $this->source;
        }
        set {
            if (!isset($this->source) || $this->source !== $value) {
                $this->recordSelector = null;
            }
            $this->source = $value;
        }
    }

    public ?string $selectorField = 'id' {
        get {
            return $this->selectorField;
        }
        set {
            if ($this->selectorField !== $value) {
                $this->recordSelector = null;
            }
            $this->selectorField = $value;
        }
    }

    public ?string $selectorValue {
        get => $this->recordSelector === null ? null : (string) $this->recordSelector;
        set => $this->recordSelector = $value;
    }

    public array $dynamicProperties = [] {
        get => $this->dynamicProperties;
    }

    public ?array $protectedProperties = null {
        get => $this->protectedProperties;
    }

    public ?array $fillableProperties = null {
        get => $this->fillableProperties;
    }

    public ?array $hiddenProperties = null {
        get => $this->hiddenProperties;
    }

    public array $blacklistedProperties = [] {
        get => $this->blacklistedProperties;
    }

    public function __construct(
        mixed $searchValue = null,
        ?string $source = null,
        ?string $selectorField = null,
        ?DataBase $database = null,
    ) {
        $this->db = $database ?? new DataBase();
        $this->source = $source ?? $this->inferSourceName();
        $this->selectorField = $selectorField ?? 'id';

        if ($searchValue !== null) {
            $this->setSelectorValue($searchValue);
            $row = $this->db->source($this->source)
                ->whereEquals($this->selectorField, $this->recordSelector)
                ->first();

            if ($row === null) {
                $this->setSelectorValue(null);
            } else {
                $this->fromArray($row);
                $this->setSelectorValue($row[$this->selectorField] ?? $searchValue);
            }
        }
    }

    public function useDatabase(DataBase $database): static
    {
        $this->db = $database;
        return $this;
    }

    public function inferSourceName(): string
    {
        $class = new ReflectionClass($this);
        if ($class->isAnonymous()) {
            $class = $class->getParentClass();
        }

        return StringHelper::camelToSnake($class->getShortName());
    }

    public function setSource(string $source): IModel
    {
        $this->source = $source;
        return $this;
    }

    public function setSelectorField(string $selectorField): IModel
    {
        $this->selectorField = $selectorField;
        return $this;
    }

    public function setSelectorValue(mixed $selectorValue): IModel
    {
        if ($selectorValue !== null && !is_int($selectorValue) && !is_string($selectorValue)) {
            throw new InvalidArgumentException('The selector value must be an integer, a string or null.');
        }

        $this->recordSelector = $selectorValue;
        return $this;
    }

    /**
     * @throws JsonException
     * @throws InvalidArgumentException
     */
    public function fill(array|string $data): IModel
    {
        if (is_string($data)) {
            $json = $data;
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data) || !str_starts_with(ltrim($json), '{')) {
                throw new InvalidArgumentException('Model data must be a JSON object.');
            }
        }

        if ($this->fillableProperties !== null) {
            $data = array_intersect_key($data, array_fill_keys($this->fillableProperties, true));
        }

        $excluded = array_fill_keys([
            ...($this->protectedProperties ?? []),
            ...$this->blacklistedProperties,
        ], true);

        return $this->fromArray(array_diff_key($data, $excluded));
    }

    /** @throws JsonException */
    public function export(bool $json = false): string|array
    {
        $excluded = array_fill_keys([
            ...($this->hiddenProperties ?? []),
            ...$this->blacklistedProperties,
        ], true);
        $attributes = array_diff_key($this->toArray(), $excluded);

        return $json ? json_encode($attributes, flags: JSON_THROW_ON_ERROR) : $attributes;
    }

    public function save(): int|null|string
    {
        $attributes = array_diff_key($this->persistenceAttributes(), array_fill_keys($this->blacklistedProperties, true));
        $selectorField = $this->selectorField;
        $explicitSelector = $selectorField === null ? null : ($attributes[$selectorField] ?? null);

        if ($selectorField !== null && $explicitSelector === null) {
            unset($attributes[$selectorField]);
        }
        if ($explicitSelector !== null && !is_int($explicitSelector) && !is_string($explicitSelector)) {
            throw new InvalidArgumentException('The selector attribute must be an integer or a string.');
        }

        $schema = $this->db->schema();
        $definition = $schema instanceof ISourceManager ? $schema->definition($this->source) : null;
        foreach ($definition?->fields ?? [] as $column) {
            $hasDatabaseValue = ($column instanceof IIdentityField && $column->generated)
                || (in_array($column->name, self::TIMESTAMP_FIELDS, true)
                    && $column->defaultValue?->kind === IFieldDefault::CURRENT_TIMESTAMP);
            if ($hasDatabaseValue && ($attributes[$column->name] ?? null) === null) {
                unset($attributes[$column->name]);
            }
        }
        if ($definition === null && $schema instanceof ISourceManager
            && array_any(self::TIMESTAMP_FIELDS, static fn(string $name): bool =>
                array_key_exists($name, $attributes) && $attributes[$name] === null)
            && $schema->fieldExists($this->source, 'creation_date')
            && $schema->fieldExists($this->source, 'modification_date')) {
            foreach (self::TIMESTAMP_FIELDS as $name) {
                if (($attributes[$name] ?? null) === null) {
                    unset($attributes[$name]);
                }
            }
        }
        $id = $this->db->source($this->source)->insert($attributes);
        $keyFields = $definition?->primaryKeyFields ?? ($selectorField === null ? [] : [$selectorField]);
        $primary = count($keyFields) === 1 ? $keyFields[0] : null;
        if ($id !== null && $primary !== null && !array_key_exists($primary, $attributes)) {
            $this->fromArray([$primary => $id]);
        }
        $selector = $explicitSelector;
        if ($selector === null && $selectorField !== null && $primary === $selectorField) {
            $selector = $id;
        }
        $this->setSelectorValue($selector);

        return $id;
    }

    public function update(): void
    {
        $field = $this->selectorField;
        $selector = $this->recordSelector;
        if ($field === null || $field === '' || $selector === null) {
            throw new LogicException('A selector field and value are required to update a model.');
        }

        $schema = $this->db->schema();
        $definition = $schema instanceof ISourceManager ? $schema->definition($this->source) : null;
        $timestamps = $definition !== null
            ? array_any($definition->fields, static fn(IFieldDefinition $column): bool =>
                $column->name === 'modification_date'
                && $column->type === 'datetime'
                && $column->defaultValue?->kind === IFieldDefault::CURRENT_TIMESTAMP)
            : $schema instanceof ISourceManager
                && $schema->fieldExists($this->source, 'creation_date')
                && $schema->fieldExists($this->source, 'modification_date');
        $excluded = array_fill_keys([
            $field,
            ...($definition?->primaryKeyFields ?? []),
            ...$this->blacklistedProperties,
            ...($this->protectedProperties ?? []),
        ], true);
        $attributes = array_diff_key($this->persistenceAttributes(), $excluded);
        if ($timestamps) {
            unset($attributes['creation_date'], $attributes['modification_date']);
        }
        if ($attributes === []) {
            return;
        }
        if ($timestamps && !isset($excluded['modification_date'])) {
            $attributes['modification_date'] = gmdate('Y-m-d H:i:s');
        }

        if ($definition !== null) {
            if ($definition->primaryKeyFields !== [$field] && !array_any(
                $definition->indexes,
                static fn(array $index): bool => $index['unique'] && $index['fields'] === [$field],
            )) {
                throw new LogicException("Selector field {$field} must be unique.");
            }
            $this->db->source($this->source)->whereEquals($field, $selector)->update($attributes);
            return;
        }

        $this->db->transaction(function (DataBase $database) use ($field, $selector, $attributes): void {
            $matches = count($database->source($this->source)->whereEquals($field, $selector)->select([$field])->limit(2)->get());
            if ($matches > 1) {
                throw new LogicException("Selector field {$field} matches multiple records.");
            }
            if ($matches === 1) {
                $database->source($this->source)->whereEquals($field, $selector)->update($attributes);
            }
        });
    }

    public function delete(): void
    {
        $field = $this->selectorField;
        $selector = $this->recordSelector;
        if ($field === null || $field === '' || $selector === null) {
            throw new LogicException('A selector field and value are required to delete a model.');
        }

        $schema = $this->db->schema();
        $definition = $schema instanceof ISourceManager ? $schema->definition($this->source) : null;
        if ($definition !== null) {
            if ($definition->primaryKeyFields !== [$field] && !array_any(
                $definition->indexes,
                static fn(array $index): bool => $index['unique'] && $index['fields'] === [$field],
            )) {
                throw new LogicException("Selector field {$field} must be unique.");
            }
            $this->db->source($this->source)->whereEquals($field, $selector)->delete();
        } else {
            $this->db->transaction(function (DataBase $database) use ($field, $selector): void {
                $matches = count($database->source($this->source)->whereEquals($field, $selector)->select([$field])->limit(2)->get());
                if ($matches > 1) {
                    throw new LogicException("Selector field {$field} matches multiple records.");
                }
                if ($matches === 1) {
                    $database->source($this->source)->whereEquals($field, $selector)->delete();
                }
            });
        }

        $this->setSelectorValue(null);
    }

    protected function persistenceAttributes(): array
    {
        return $this->toArray();
    }

    public function fromArray(array $data): IModel
    {
        foreach ($data as $name => $value) {
            if (!is_string($name) || in_array($name, self::INTERNAL_PROPERTIES, true)) {
                continue;
            }

            if (property_exists($this, $name)) {
                $property = new ReflectionProperty($this, $name);
                if (!$property->isPublic() || $property->isStatic() || $property->isReadOnly()
                    || $property->isPrivateSet() || $property->isProtectedSet()
                    || ($property->isVirtual() && !$property->hasHook(PropertyHookType::Set))) {
                    continue;
                }
            }
            $this->{$name} = $value;
        }

        return $this;
    }

    public function toArray(): array
    {
        $attributes = [];
        foreach ($this->dynamicProperties as $name => $value) {
            if (is_string($name) && !property_exists($this, $name)) {
                $attributes[$name] = $value;
            }
        }

        foreach ((new ReflectionClass($this))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if (!$property->isStatic() && !in_array($name, self::INTERNAL_PROPERTIES, true)
                && $property->isInitialized($this)) {
                $attributes[$name] = $property->getValue($this);
            }
        }

        return $attributes;
    }

    public function fromJson(string $json): IModel
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || !str_starts_with(ltrim($json), '{')) {
            throw new InvalidArgumentException('Model data must be a JSON object.');
        }

        return $this->fromArray($data);
    }

    /** @throws JsonException */
    public function toJson(): string
    {
        return json_encode($this->export(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }


    public function schema(): ISourceManager
    {
        $schema = $this->db->schema();
        if (!$schema instanceof ISourceManager) {
            throw new LogicException('The database connection does not support model migrations.');
        }

        return $schema;
    }

    public function checkTable(string $table): bool
    {
        $schema = $this->db->schema();

        return $schema instanceof ISchemaEditor && $schema->sourceExists($table);
    }

    public function checkColumn(string $table, string $column): bool
    {
        $schema = $this->db->schema();

        return $schema instanceof ISchemaEditor && $schema->fieldExists($table, $column);
    }

    public function migrate(int $ownerId, ?string $sourceName = null): bool
    {
        $schema = $this->schema();
        $source = $sourceName ?? $this->source;
        if ($schema->sourceExists($source)) {
            return false;
        }

        $defaults = $this->db->connection()->fieldDefaults();
        $sourceBlueprint = $schema->define($source)->ownedBy($ownerId)->field(Field::INT('id')->generated());
        $excluded = [
            'id', ...self::TIMESTAMP_FIELDS, ...self::INTERNAL_PROPERTIES, ...$this->blacklistedProperties,
        ];
        $selector = $this->selectorField;
        $hasSelector = $selector === null || $selector === 'id';
        foreach ((new ReflectionClass($this))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if ($property->isStatic() || in_array($name, $excluded, true)) {
                continue;
            }

            $column = Field::fromType($property->getType() ?? 'mixed', $name);
            if ($name === $selector) {
                if (!in_array($column->build()->type, ['integer', 'string'], true)) {
                    throw new LogicException("Selector field {$selector} must have an integer or string type.");
                }
                $column->unique();
                $hasSelector = true;
            }
            $sourceBlueprint->field($column);
        }
        if (!$hasSelector) {
            throw new LogicException("Selector field {$selector} must be a model attribute included in the migration.");
        }

        foreach (self::TIMESTAMP_FIELDS as $name) {
            $sourceBlueprint->field(Field::DATETIME($name)->default($defaults::dateTime()));
        }
        $sourceBlueprint->create();
        $this->setSource($source);

        return true;
    }

    public function __set(string $name, mixed $value): void
    {
        if (!property_exists($this, $name)) {
            $properties = $this->dynamicProperties;
            $properties[$name] = $value;
            $this->dynamicProperties = $properties;
        }
    }

    public function __isset(string $name): bool
    {
        if (property_exists($this, $name)) {
            $property = new ReflectionProperty($this, $name);
            return $property->isPublic()
                && !$property->isStatic()
                && $property->isInitialized($this)
                && isset($this->{$name});
        }

        return isset($this->dynamicProperties[$name]);
    }

    public function __get(string $name): mixed
    {
        if (!self::__isset($name)) {
            return null;
        }

        return property_exists($this, $name) ? $this->{$name} : $this->dynamicProperties[$name];
    }

    /** @throws JsonException */
    public function __toString(): string
    {
        return $this->toJson();
    }

    public function __clone()
    {
        // Clones keep the same connection and selector.
    }
}
