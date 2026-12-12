<?php

namespace setting\model;

use dbms\facade\DataBase;
use model\Model;

class SettingModel extends Model
{
    public int $id;
    public ?int $package_id;
    public string $package_name;
    public string $name;
    public mixed $value;
    public string $value_type;
    public string $category;
    public ?string $constName = null;
    public int $required_permission_level = 1;

    public array $blacklistedProperties = ['constName', 'package_name'];

    public function __construct(int $id, string $package_name, array $data, ?DataBase $database = null)
    {
        parent::__construct(source: 'awt_setting', database: $database);
        $this->fromArray(['id' => $id, 'package_name' => $package_name] + $data);
        $this->setSelectorValue($id);
    }

    public function setValue(mixed $value): self
    {
        $this->db->source($this->source)->whereEquals('id', $this->id)->update(['value' => $value]);
        $this->value = $value;

        return $this;
    }

    public function createObjectConstant(): self
    {
        $this->constName = strtoupper(str_replace(" ", "_", strtoupper($this->package_name)) . "_" . str_replace(" ", "_", strtoupper($this->name)));

        if (!defined("SETT_" . $this->constName)) {
            define("SETT_" . $this->constName, $this->getObject());
        }

        return $this;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getObject(): self
    {
        return $this;
    }
}