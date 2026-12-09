<?php

declare(strict_types=1);

/**
 * Waits until the database in DDM_TEST_DATABASE_URL accepts connections (up to 120 s).
 * For SQL Server, also creates the database named in the URL, which the image does not do.
 */

use Doctrine\DBAL\DriverManager;
use ErickComp\DeclarativeDatabaseMigrations\Tests\Integration\IntegrationTestCase;

require dirname(__DIR__) . '/vendor/autoload.php';

$url = (string) getenv('DDM_TEST_DATABASE_URL');

if ($url === '') {
    exit(0);
}

$deadline = time() + 120;

if (str_starts_with($url, 'sqlsrv:') || str_starts_with($url, 'mssql:')) {
    $database = basename((string) parse_url($url, PHP_URL_PATH));
    $server   = preg_replace('#/[^/]*$#', '/master', $url);

    while (true) {
        try {
            putenv('DDM_TEST_DATABASE_URL=' . $server);
            $connection = IntegrationTestCase::connect();
            $connection->executeStatement(sprintf("IF DB_ID('%s') IS NULL CREATE DATABASE [%s]", $database, $database));
            putenv('DDM_TEST_DATABASE_URL=' . $url);
            break;
        } catch (Throwable $e) {
            if (time() > $deadline) {
                fwrite(STDERR, 'SQL Server is not ready: ' . $e->getMessage() . "\n");
                exit(1);
            }

            sleep(2);
        }
    }
}

while (true) {
    try {
        IntegrationTestCase::connect()->executeQuery('SELECT 1');
        echo "Database is ready.\n";
        exit(0);
    } catch (Throwable $e) {
        if (time() > $deadline) {
            fwrite(STDERR, 'Database is not ready: ' . $e->getMessage() . "\n");
            exit(1);
        }

        sleep(2);
    }
}
