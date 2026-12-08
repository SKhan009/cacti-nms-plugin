<?php
namespace IcctChat;

/** Read only the local database credentials, even on a connected remote poller. */
function localDatabase(string $base): \PDO
{
    require $base . '/include/config.php';
    $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_TIMEOUT => 5];
    if (!empty($database_ssl)) {
        foreach (['database_ssl_ca' => \PDO::MYSQL_ATTR_SSL_CA, 'database_ssl_cert' => \PDO::MYSQL_ATTR_SSL_CERT,
            'database_ssl_key' => \PDO::MYSQL_ATTR_SSL_KEY] as $name => $option) {
            if (!empty($$name)) $options[$option] = $$name;
        }
        $options[\PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    return new \PDO('mysql:host=' . $database_hostname . ';port=' . ($database_port ?? 3306) .
        ';dbname=' . $database_default . ';charset=utf8mb4', $database_username, $database_password, $options);
}
