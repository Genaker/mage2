<?php

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(ComponentRegistrar::MODULE, 'Mage_Mage', __DIR__);

// The class Mage has no namespace, so Composer does not find it by itself. It is loaded only when somebody uses it.
// The second part is for the module in app/code instead of vendor.
spl_autoload_register(static function (string $class): void {
    $file = match (true) {
        $class === 'Mage' => __DIR__ . '/Mage.php',
        str_starts_with($class, 'Mage\\') => __DIR__ . '/' . str_replace('\\', '/', substr($class, 5)) . '.php',
        default => null,
    };
    if ($file && is_file($file)) {
        require_once $file;
    }
});
