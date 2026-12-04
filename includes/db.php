<?php
// includes/db.php
date_default_timezone_set('America/Bogota');

require_once __DIR__ . '/config.php';

class DB {
    private static ?PDO $pdo = null;

    public static function getConnection(): PDO {
        global $servername, $username, $password, $database, $options;

        if (self::$pdo === null) {
            $dsn = "mysql:host={$servername};dbname={$database};charset=utf8mb4";

            $defaultOptions = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];

            $pdoOptions = is_array($options ?? null)
                ? ($options + $defaultOptions)
                : $defaultOptions;

            try {
                self::$pdo = new PDO($dsn, $username, $password, $pdoOptions);
                self::$pdo->exec("SET time_zone = '-05:00'");
            } catch (PDOException $e) {
                error_log('Error crítico de conexión DB: ' . $e->getMessage());
                http_response_code(500);
                exit('Error interno de conexión con la base de datos.');
            }
        }

        return self::$pdo;
    }
}