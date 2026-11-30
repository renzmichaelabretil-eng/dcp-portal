<?php
declare(strict_types=1);

// Copy to config/database.php on the server and fill in the MySQL details from hPanel.
// Never commit the real file.
return [
    'driver' => 'mysql',
    'host' => 'localhost',
    'port' => '3306',
    'database' => 'DATABASE_NAME',
    'username' => 'DATABASE_USER',
    'password' => 'DATABASE_PASSWORD',
];
