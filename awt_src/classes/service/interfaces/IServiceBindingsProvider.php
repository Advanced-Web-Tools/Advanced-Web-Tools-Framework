<?php
namespace service\interfaces;

interface IServiceBindingsProvider extends IServiceProvider
{
    /** @return array<class-string, class-string> Interface => implementation class. */
    public static function getServiceBindings(): array;
}
