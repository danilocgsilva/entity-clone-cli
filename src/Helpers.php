<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli;

use Danilocgsilva\EntityClone\Domain;
use Danilocgsilva\EntityClone\EntityManagerFactory;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Doctrine\ORM\EntityManagerInterface;
use PDO;
use RuntimeException;

class Helpers
{
    public static function createEntityManager(): EntityManagerInterface
    {
        return EntityManagerFactory::create(
            projectRoot: __DIR__ . '/..',
            entityPaths: [__DIR__ . '/../src/Entities'],
        );
    }

    public static function createPdoFromDatabaseConnectionEntity(DatabaseAccess $databaseAccess): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s',
            $databaseAccess->getHost(),
            $databaseAccess->getPort(),
            $databaseAccess->getDatabaseName()
        );

        return new PDO(
            $dsn,
            $databaseAccess->getUser(),
            $databaseAccess->getPassword(),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]
        );
    }

    public static function createPdoFromDatabaseAccessId(
        int $id,
        EntityManagerInterface $entityManager
    ): PDO {
        $databaseAccess = $entityManager->find(DatabaseAccess::class, $id);
        if (!$databaseAccess) {
            throw new RuntimeException("DatabaseAccess with id {$id} not found");
        }

        if (!$databaseAccess->getHost()) {
            throw new RuntimeException(
                "Incomplete database access configuration for id {$id}: database host is missing at the register."
            );
        }

        return self::createPdoFromDatabaseConnectionEntity($databaseAccess);
    }

    public static function createDomainFromDatabaseConnectionEntity(DatabaseAccess $databaseAccess): Domain
    {
        return new Domain(self::createPdoFromDatabaseConnectionEntity($databaseAccess));
    }
}
