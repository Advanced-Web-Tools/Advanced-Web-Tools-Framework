<?php
$serviceReplacements = (static function (): array {
    if (!defined('FRAMEWORK_STORAGE')) {
        return [];
    }

    $path = FRAMEWORK_STORAGE . 'services.php';
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }

    try {
        $entries = require $path;
    } catch (\ParseError) {
        return [];
    }
    if (!is_array($entries)) {
        return [];
    }

    $replacements = [];
    foreach ($entries as $entry) {
        if (($entry['autoload'] ?? false) === true
            && is_string($entry['service'] ?? null)
            && is_string($entry['implementation'] ?? null)) {
            $replacements[strtolower($entry['service'])] = $entry['implementation'];
        }
    }
    return $replacements;
})();

spl_autoload_register(static function (string $className) use ($serviceReplacements): void {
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
