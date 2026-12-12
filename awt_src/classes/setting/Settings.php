<?php

namespace setting;

use dbms\facade\DataBase;
use setting\model\SettingModel;

class Settings
{
    private DataBase $database;
    private array $settings;
    public function __construct(?DataBase $database = null)
    {
        $this->database = $database ?? new DataBase();
        $this->settings = [];
    }

    public function fetchSettings(): self
    {
        $result = $this->database->source('awt_setting')
            ->with('awt_package', 'id', 'awt_setting.package_id')
            ->select([
                'awt_setting.id', 'package_name' => 'awt_package.name', 'awt_setting.package_id',
                'awt_setting.name', 'awt_setting.value', 'awt_setting.value_type',
                'awt_setting.category', 'awt_setting.required_permission_level',
            ])->get();

        foreach ($result as $setting) {
            $this->settings[$setting["id"]] = new SettingModel($setting["id"], $setting["package_name"], $setting, $this->database);
        }

        return $this;
    }

    public function initSettings(): self
    {
        foreach ($this->settings as $setting) {
            $setting->createObjectConstant();
        }
        return $this;
    }

    public function getSettings(): array
    {
        return $this->settings;
    }

    public function getSetting(string $name): ?SettingModel
    {
        foreach ($this->settings as $setting) {
            if ($setting->getName() === $name) {
                return $setting;
            }
        }

        return null;
    }

    public function createSetting(int $package_id, string $name, string $value, int $perm, string $value_type = "text", string $category = "Miscellaneous"): int
    {


        $filters = $this->database->connection()->filters();
        $existing = $this->database->source('awt_setting')->select(['id'])
            ->where($filters::allOf($filters::eq('package_id', $package_id), $filters::eq('name', $name)))
            ->first();
        if ($existing !== null) {
            return 0;
        }

        return (int) $this->database->source('awt_setting')->insert([
            'package_id' => $package_id,
            'name' => $name,
            'value' => $value,
            'value_type' => $value_type,
            'category' => $category,
            'required_permission_level' => $perm,
        ]);
    }
}
