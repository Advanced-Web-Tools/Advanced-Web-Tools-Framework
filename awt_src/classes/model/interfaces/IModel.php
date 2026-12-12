<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IModel.php
 * Created: 11/12/2026, 21:53
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace model\interfaces;

use dbms\interfaces\ISourceManager;

interface IModel
{
    /**
     * Name of the source in the database.
     * Ex. `awt_admin`
     * @var string
     */
    public string $source { get; }

    /**
     * Name of the field that is used to select the model.
     * Ex. `id`
     * @var string|null
     */
    public ?string $selectorField { get; }

    /**
     * String representation of the stored selector value, or null when unset.
     * @var string|null
     */
    public ?string $selectorValue { get; }

    /**
     * Used to store dynamic properties.
     * Used in `__set` and `__get` methods.
     * @var array
     */
    public array $dynamicProperties { get; }

    /**
     * Attributes excluded from fill() and update().
     * @var array|null
     */
    public ?array $protectedProperties { get; }

    /**
     * Attributes eligible for fill(). Null leaves the list unrestricted, and an empty list allows none.
     * @var array|null
     */
    public ?array $fillableProperties { get; }

    /**
     * Attributes excluded from export(), toJson() and __toString().
     * @var array|null
     */
    public ?array $hiddenProperties { get; }

    /**
     * Attributes excluded from fill(), export() and database writes.
     * @var array
     */
    public array $blacklistedProperties { get; }
    /**
     * Infers the name of the source from the model's class name.
     * Converts camelCase and PascalCase names to snake_case.
     * @return string
     */
    public function inferSourceName(): string;

    /**
     * Sets the model source and clears the stored selector when the source changes.
     * @param string $source
     * @return self
     */
    public function setSource(string $source): self;

    /**
     * Sets the selector field and clears its stored value when the field changes.
     * @param string $selectorField
     * @return self
     */
    public function setSelectorField(string $selectorField): self;

    /**
     * Sets or clears the selector used for update and delete.
     * @param int|string|null $selectorValue
     * @return self
     * @throws \InvalidArgumentException If the value is neither an integer, a string nor null.
     */
    public function setSelectorValue(mixed $selectorValue): self;

    /**
     * Fills attributes from an associative array or a JSON object.
     * Protected, blacklisted and internal properties are excluded.
     * @param array<string, mixed>|string $data
     * @return self
     * @throws \JsonException If the JSON is invalid.
     * @throws \InvalidArgumentException If the JSON root is not an object.
     */
    public function fill(array|string $data): self;


    /**
     * Exports the model's filtered attributes as an associative array or a JSON string.
     * Respecting hidden and blacklisted properties.
     * @param bool $json Whether to encode the filtered attributes as JSON.
     * @return array<string, mixed>|string The filtered attributes when $json is false,
     *                                     or their JSON representation when it is true.
     */
    public function export(bool $json = false): string|array;

    /**
     * Inserts a new record, excluding blacklisted attributes.
     * An explicit selector attribute is preserved. A generated identifier is stored when it belongs to the selector field.
     * @return int|string|null The identifier returned by the provider, when available.
     */
    public function save(): int|null|string;

    /**
     * Updates the record identified by the stored selector.
     * The source should enforce uniqueness on the selector field.
     * The selector, known primary key fields, and protected and blacklisted attributes are excluded from the update.
     * @throws \LogicException If the selector is missing or fails the uniqueness check.
     */
    public function update(): void;

    /**
     * Deletes the record identified by the stored selector and clears the stored value.
     * The source should enforce uniqueness on the selector field.
     * @throws \LogicException If the selector is missing or fails the uniqueness check.
     */
    public function delete(): void;

    /**
     * Assigns trusted attributes while excluding internal and non-writable properties.
     * @param array<string, mixed> $data
     * @return self
     */
    public function fromArray(array $data): self;

    /**
     * Returns declared public and dynamic attributes as a flat array.
     * Use export() when hidden and blacklisted attributes must be excluded.
     * @return array<string, mixed>
     */
    public function toArray(): array;

    /**
     * Assigns trusted attributes from a JSON object using the same rules as fromArray().
     * @param string $json
     * @return self
     * @throws \JsonException If the JSON is invalid.
     * @throws \InvalidArgumentException If the JSON root is not an object.
     */
    public function fromJson(string $json): self;


    /**
     * Encodes the filtered attributes from export() as JSON.
     * @return string
     */
    public function toJson(): string;


    /**
     * Returns the schema manager for the model's database connection.
     * @throws \LogicException If the connection does not support model migrations.
     */
    public function schema(): ISourceManager;

    /** Checks whether a table exists on the model's connection. */
    public function checkTable(string $table): bool;

    /** Checks whether a column exists in the given table on the model's connection. */
    public function checkColumn(string $table, string $column): bool;

    /**
     * Creates a source from the model's declared attributes and selects it on success.
     * Pass 0 for a source without a package owner. A null source name uses the current source.
     * @return bool True when the source is created, false when it already exists.
     */
    public function migrate(int $ownerId, ?string $sourceName = null): bool;

    /**
     * Dynamic setter for model properties.
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set(string $name, mixed $value): void;

    /**
     * Checks if a readable property is set to a value other than null.
     * @param string $name
     * @return bool
     */
    public function __isset(string $name): bool;

    /**
     * Dynamic getter for model properties.
     * @param string $name
     * @return mixed
     */
    public function __get(string $name): mixed;

    /**
     * Returns a JSON string representation of the model.
     * @return string
     */
    public function __toString(): string;

    public function __clone();
}
