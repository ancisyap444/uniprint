<?php
/** Loads the config, sets the timezone and registers the class autoloader. */
declare(strict_types=1);

define('UNIPRINT_ROOT', dirname(__DIR__));

// Autoloader: class UniPrint\Core\Router  ->  src/Core/Router.php
spl_autoload_register(function (string $class): void {
    $prefix = 'UniPrint\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

\UniPrint\Core\Config::load();
date_default_timezone_set(\UniPrint\Core\Config::get('timezone', 'Asia/Manila'));
