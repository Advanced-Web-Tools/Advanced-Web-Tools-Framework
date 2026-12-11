<?php

namespace dbms\interfaces;

interface IIdentityField extends IFieldDefinition
{
    /** Generate an identifier when the field is omitted on insert. */
    public bool $generated { get; }
}
