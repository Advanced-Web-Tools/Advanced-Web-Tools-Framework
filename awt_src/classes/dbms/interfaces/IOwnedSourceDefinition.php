<?php

namespace dbms\interfaces;

interface IOwnedSourceDefinition extends ISourceDefinition
{
    /** Package ownership in the logical source definition. */
    public ?int $ownerId { get; }
}
