<?php
declare(strict_types=1);

// Copy to security.php and set a 64-character hexadecimal key generated with:
// php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
return [
    'login_rate_limit_key' => '',
];
