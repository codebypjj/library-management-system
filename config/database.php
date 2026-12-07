
<?php
// Default local development configuration
$config = [
    'host'     => getenv('DB_HOST') ?: '127.0.0.1',
    'dbname'   => getenv('DB_NAME') ?: 'library_db',
    'username' => getenv('DB_USER') ?: 'root',
    'password' => getenv('DB_PASS') ?: '',
];

// Load private local/production credentials if available
$localConfig = __DIR__ . '/database.local.php';

if (file_exists($localConfig)) {
    $privateConfig = require $localConfig;

    if (is_array($privateConfig)) {
        $config = array_merge($config, $privateConfig);
    }
}

try {
    $dsn = "mysql:host={$config['host']};"
        . "dbname={$config['dbname']};"
        . "charset=utf8mb4";

    $pdo = new PDO(
        $dsn,
        $config['username'],
        $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());

    http_response_code(500);
    exit('Database connection failed. Please try again later.');
}
