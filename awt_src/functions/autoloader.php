<?php

use service\ServiceRepository;

$serviceReplacements = [];
spl_autoload_register(static function (string $className) use (&$serviceReplacements): void {
    $replacement = $serviceReplacements[strtolower($className)] ?? null;
    if ($replacement !== null && class_exists($replacement)) {
        if (!class_exists($className, false)) {
            class_alias($replacement, $className, false);
        }
        return;
    }

    $classFile = str_replace('\\', DIRECTORY_SEPARATOR, $className) . '.php';
    if (is_file(CLASSES . $classFile)) {
        include_once CLASSES . $classFile;
    } elseif (is_file(PACKAGES . $classFile)) {
        include_once PACKAGES . $classFile;
    }
});

if (defined('CONFIG')) {
    $serviceReplacements = ServiceRepository::getStoredReplacements();
}
