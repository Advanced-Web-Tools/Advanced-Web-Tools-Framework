<?php

namespace dbms;

use dbms\exceptions\ProviderException;
use dbms\interfaces\IServiceResolver;

class ServiceResolver implements IServiceResolver
{
    private readonly array $bindings;

    public function __construct(array $bindings)
    {
        $this->bindings = array_change_key_case($bindings, CASE_LOWER);
    }

    public static function merge(array $defaults, array ...$overrides): array
    {
        return array_replace(array_change_key_case($defaults, CASE_LOWER), ...array_map(
            static fn(array $layer): array => array_change_key_case($layer, CASE_LOWER),
            $overrides,
        ));
    }

    public static function create(array $bindings): IServiceResolver
    {
        $implementation = (new self($bindings))->implementation(IServiceResolver::class);
        return new $implementation($bindings);
    }

    public function has(string $contract): bool
    {
        return isset($this->bindings[strtolower($contract)]);
    }

    public function implementation(string $contract): string
    {
        $implementation = $this->bindings[strtolower($contract)] ?? null;
        if (!is_string($implementation) || !is_subclass_of($implementation, $contract)
            || (new \ReflectionClass($implementation))->isAbstract()) {
            throw new ProviderException("Invalid or missing implementation for {$contract}.");
        }
        return $implementation;
    }
}
