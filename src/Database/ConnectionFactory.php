<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

use EnrolmentSync\Config\DatabaseConfig;
use PDO;

final class ConnectionFactory
{
    public static function create(DatabaseConfig $config): PDO
    {
        $pdo = new PDO(
            $config->dsn(),
            $config->user,
            $config->password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );

        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }
}
