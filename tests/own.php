<?php

// With MAILX set to a folder, its classes are tested in this process instead of the installed ones. To be loaded after the
// autoloader and before the panel starts. The provider stays the installed one: it brings the routes and the settings, which name
// the classes that are then read from that folder.
declare(strict_types=1);

$code = getenv('MAILX') ?: null;
if ($code !== null) {
    spl_autoload_register(static function (string $class) use ($code): void {
        if (str_starts_with($class, 'Mailx\\') && ! str_ends_with($class, 'Provider') && is_file($file = "$code/php/".substr($class, strlen('Mailx\\')).'.php')) {
            require $file;
        }
    }, true, true);
    // All of them now: once the panel has started, its own loader for the installed extension is asked first.
    foreach (glob("$code/php/*.php") as $file) {
        str_ends_with($file, 'Provider.php') || class_exists('Mailx\\'.basename($file, '.php')) || trait_exists('Mailx\\'.basename($file, '.php'));
    }
}
