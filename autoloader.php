<?php

spl_autoload_register(function ($class) {
    // 正确的命名空间前缀，长度为7
    $prefix = 'LiuYao\\';

    $base_dir = __DIR__ . '/src/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);

    // 使用反斜杠的明确写法
    $file = $base_dir . str_replace('\\', '/', $relative_class) . '.php';

    if (file_exists($file)) {
        require $file;
    }
});

