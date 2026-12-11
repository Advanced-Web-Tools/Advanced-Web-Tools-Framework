<?php

namespace dbms\interfaces;

interface IAdapterFactory
{
    public function connect(array $options, IServiceResolver $services, ISourcesList $sources): IDatabaseAdapter;
}
