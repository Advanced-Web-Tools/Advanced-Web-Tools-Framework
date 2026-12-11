<?php

namespace dbms\interfaces;

interface IServiceResolver
{
    /**
     * @template T of object
     * @param class-string<T> $contract
     * @return class-string<T>
     */
    public function implementation(string $contract): string;
    public function has(string $contract): bool;
}
