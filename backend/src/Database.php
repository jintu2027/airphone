<?php
declare(strict_types=1);
namespace Airphone;
use PDO;
final class Database {
    public static function connect(): PDO {
        $host = getenv('DB_HOST') ?: 'mysql';
        $port = getenv('DB_PORT') ?: '3306';
        $name = getenv('DB_DATABASE') ?: 'airphone';
        $user = getenv('DB_USERNAME') ?: 'airphone';
        $pass = getenv('DB_PASSWORD') ?: '';
        return new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
}
