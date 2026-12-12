<?php

declare(strict_types=1);

namespace fixtures;

use model\Model;

final class TestModel extends Model
{
    public ?int $id = null;
    public string $title;
    public ?string $summary = null;
    public ?string $creation_date = null;
    public ?string $modification_date = null;
    public mixed $value = 'mixed';
    public static string $staticAttribute = 'static';
    public string $excluded = 'blacklisted';
    public array $blacklistedProperties = ['excluded'];
}
