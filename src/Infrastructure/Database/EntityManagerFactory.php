<?php

declare(strict_types=1);

namespace TuskPress\Infrastructure\Database;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMSetup;
use Doctrine\DBAL\DriverManager;

class EntityManagerFactory
{
    public function __invoke(): EntityManagerInterface
    {
        $paths = [__DIR__ . '/../../Domain'];
        $isDevMode = filter_var($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: false, FILTER_VALIDATE_BOOL);

        $config = ORMSetup::createAttributeMetadataConfiguration($paths, $isDevMode);

        $dbParams = [
            'driver'   => 'pdo_mysql',
            'host'     => \Tusk\Config\Env::get('DB_HOST', 'db'),
            'port'     => (int) (\Tusk\Config\Env::get('DB_PORT', '3306')),
            'dbname'   => \Tusk\Config\Env::get('DB_NAME', 'wordpress'),
            'user'     => \Tusk\Config\Env::get('DB_USER', 'root'),
            'password' => \Tusk\Config\Env::get('DB_PASSWORD', ''),
            'charset'  => \Tusk\Config\Env::get('DB_CHARSET', 'utf8mb4'),
        ];

        $dbalConnection = DriverManager::getConnection($dbParams, $config);

        return new EntityManager($dbalConnection, $config);
    }
}
