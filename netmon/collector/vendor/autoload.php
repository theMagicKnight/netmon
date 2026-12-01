<?php
// Fremdbibliotheken für die SSH-Abfrage der Platten (ohne Composer)
//   phpseclib 3.0.59 (MIT) – https://github.com/phpseclib/phpseclib
//   paragonie/constant_time_encoding 3.1.5 (MIT) – https://github.com/paragonie/constant_time_encoding
// Liegt unter collector/, das .htaccess sperrt den Ordner für den Browser.

declare(strict_types=1);

spl_autoload_register(function (string $class): void {
    static $map = [
        'phpseclib3\\'             => __DIR__ . '/phpseclib/',
        'ParagonIE\\ConstantTime\\' => __DIR__ . '/constant_time_encoding/',
    ];
    foreach ($map as $prefix => $dir) {
        if (strncmp($class, $prefix, strlen($prefix)) === 0) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
require_once __DIR__ . '/phpseclib/bootstrap.php';
