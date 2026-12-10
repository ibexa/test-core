<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Test\Core\Schema;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySqlPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\DateTimeTzImmutableType;
use Doctrine\DBAL\Types\DateTimeTzType;
use Doctrine\DBAL\Types\StringType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Ibexa\Contracts\DoctrineSchema\Builder\SchemaBuilderInterface;
use Ibexa\Contracts\Test\Core\Bootstrapper\DatabaseSchemaHook;
use Ibexa\Contracts\Test\Core\IbexaKernelTestCase;

/**
 * Checks that the database the integration suite runs on has the schema SchemaBuilderEvent declares.
 *
 * Integration suites run once with each install path: {@see DatabaseSchemaHook}
 * executes the SchemaBuilderEvent schema, ibexa/core's DoctrineMigrationsSchemaHook runs the Doctrine
 * migrations instead. On the latter, this test is what proves both paths create the same schema; on the
 * former, it passes by construction. Since a schema change always comes with a new migration, a fresh
 * install runs all of them, so this covers every migration.
 *
 * To use it, add an empty subclass to the integration suite:
 *
 * ```php
 * final class SchemaAlignmentTest extends AbstractSchemaAlignmentTestCase
 * {
 * }
 * ```
 *
 * Override {@see getDatabaseConnection()} or {@see getSchemaBuilder()} if the suite reaches its
 * database, or builds the schema it declares, another way.
 *
 * @experimental
 */
abstract class AbstractSchemaAlignmentTestCase extends IbexaKernelTestCase
{
    private const MIGRATIONS_TABLES = ['doctrine_migration_versions', 'ibexa_doctrine_migration_versions'];

    final public function testDatabaseMatchesTheSchemaBuilderEventSchema(): void
    {
        $connection = $this->getDatabaseConnection();

        $statements = self::compareSchemas(
            self::readDatabaseSchema($connection),
            $this->getSchemaBuilder()->buildSchema(),
            $connection->getDatabasePlatform()
        );

        self::assertSame([], $statements, sprintf(
            "The database doesn't match the schema SchemaBuilderEvent declares. If Doctrine Migrations "
            . "installed it, a migration is missing or incomplete. These statements would make it match:\n%s",
            implode(";\n", $statements)
        ));
    }

    /**
     * The connection to the database the suite installs the schema in. Override it when that isn't
     * the kernel's default Doctrine connection.
     */
    protected function getDatabaseConnection(): Connection
    {
        return $this->getIbexaTestCore()->getDoctrineConnection();
    }

    /**
     * The schema builder whose schema the database is compared with. Override it when that isn't
     * the one the kernel exposes.
     */
    protected function getSchemaBuilder(): SchemaBuilderInterface
    {
        return $this->getIbexaTestCore()->getServiceByClassName(SchemaBuilderInterface::class);
    }

    private static function readDatabaseSchema(Connection $connection): Schema
    {
        $schema = $connection->getSchemaManager()->createSchema();
        if ($connection->getDatabasePlatform() instanceof MySqlPlatform) {
            self::restoreForeignKeyColumnOrder($connection, $schema);
        }

        return $schema;
    }

    /**
     * DBAL 2 reads a foreign key's columns back without ORDER BY ORDINAL_POSITION. MySQL 8.0.28 lists
     * them in the key's order anyway, 8.0.46 in the table's, so a composite foreign key whose columns
     * the table defines in another order, such as ibexa_product_specification_field_version_fk, reads
     * back with its columns swapped. DBAL then also adds an index for it that the database doesn't
     * have, as no index there starts with these columns. Both are rebuilt from the key's order.
     */
    private static function restoreForeignKeyColumnOrder(
        Connection $connection,
        Schema $schema
    ): void {
        $storedColumns = self::readStoredForeignKeyColumns($connection);
        foreach ($schema->getTables() as $table) {
            $reordered = false;
            foreach ($table->getForeignKeys() as $foreignKey) {
                $stored = $storedColumns[strtolower($table->getName() . '.' . $foreignKey->getName())] ?? null;
                if ($stored === null || $stored['local'] === $foreignKey->getLocalColumns()) {
                    continue;
                }

                $table->removeForeignKey($foreignKey->getName());
                $table->addForeignKeyConstraint(
                    $foreignKey->getForeignTableName(),
                    $stored['local'],
                    $stored['foreign'],
                    $foreignKey->getOptions(),
                    $foreignKey->getName()
                );
                $reordered = true;
            }

            if ($reordered) {
                self::dropIndexesTheDatabaseDoesNotHave($connection, $table);
            }
        }
    }

    /**
     * @return array<string, array{local: list<string>, foreign: list<string>}>
     */
    private static function readStoredForeignKeyColumns(Connection $connection): array
    {
        /**
         * @var list<array{
         *     TABLE_NAME: string,
         *     CONSTRAINT_NAME: string,
         *     COLUMN_NAME: string,
         *     REFERENCED_COLUMN_NAME: string,
         * }> $rows
         */
        $rows = $connection->fetchAllAssociative(
            'SELECT TABLE_NAME, CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_COLUMN_NAME'
            . ' FROM information_schema.KEY_COLUMN_USAGE'
            . ' WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL'
            . ' ORDER BY ORDINAL_POSITION'
        );

        $storedColumns = [];
        foreach ($rows as $row) {
            $key = strtolower($row['TABLE_NAME'] . '.' . $row['CONSTRAINT_NAME']);
            $storedColumns[$key]['local'][] = $row['COLUMN_NAME'];
            $storedColumns[$key]['foreign'][] = $row['REFERENCED_COLUMN_NAME'];
        }

        return $storedColumns;
    }

    private static function dropIndexesTheDatabaseDoesNotHave(
        Connection $connection,
        Table $table
    ): void {
        $databaseIndexes = $connection->getSchemaManager()->listTableIndexes($table->getName());
        foreach ($table->getIndexes() as $index) {
            if (!isset($databaseIndexes[strtolower($index->getName())])) {
                $table->dropIndex($index->getName());
            }
        }
    }

    /**
     * Returns the statements that would turn the database schema into the declared one, leaving out
     * what DBAL can't read back from a database the way it was declared.
     *
     * @return string[]
     */
    private static function compareSchemas(
        Schema $database,
        Schema $declared,
        AbstractPlatform $platform
    ): array {
        $database = clone $database;
        $declared = clone $declared;
        foreach (self::MIGRATIONS_TABLES as $tableName) {
            if ($database->hasTable($tableName)) {
                $database->dropTable($tableName);
            }
        }

        self::normalize($database, $platform);
        self::normalize($declared, $platform);

        return (new Comparator())->compare($database, $declared)->toSql($platform);
    }

    private static function normalize(
        Schema $schema,
        AbstractPlatform $platform
    ): void {
        self::ignoreSequences($schema);

        foreach ($schema->getTables() as $table) {
            foreach ($table->getIndexes() as $index) {
                self::normalizeIndexPrefixLengths($table, $index, $platform);
            }

            foreach ($table->getColumns() as $column) {
                self::ignoreAutoincrementOnSqlite($column, $platform);
                self::treatOverlongStringAsText($column, $platform);
                self::treatDateTimeTzAsDateTimeWithoutTimeZoneType($column, $platform);
            }
        }
    }

    /**
     * Schemas don't declare sequences, as MySQL and MariaDB have none. The only ones a database has
     * are the sequences PostgreSQL creates for SERIAL columns, and DBAL ties those to their column
     * only on a single-column primary key, so ezcontentclass_id_seq would be reported. Matching them
     * by name isn't reliable either: PostgreSQL truncates the name to 63 characters. The columns'
     * autoincrement flag is still compared.
     */
    private static function ignoreSequences(Schema $schema): void
    {
        foreach ($schema->getSequences() as $sequence) {
            $schema->dropSequence($sequence->getName());
        }
    }

    /**
     * Only MySQL and MariaDB store index prefix lengths, so other platforms read them back as null.
     * On those two, schema.yaml gives them as strings, and the database as integers.
     */
    private static function normalizeIndexPrefixLengths(
        Table $table,
        Index $index,
        AbstractPlatform $platform
    ): void {
        if ($index->isPrimary() || !$index->hasOption('lengths')) {
            return;
        }

        $lengths = $index->getOption('lengths');
        assert(is_array($lengths));

        $normalizedLengths = $platform instanceof MySqlPlatform
            ? array_map(static fn ($length): ?int => $length === null ? null : (int)$length, $lengths)
            : [];

        self::replaceIndexOptions($table, $index, ['lengths' => $normalizedLengths] + $index->getOptions());
    }

    /**
     * The autoincrement flag means nothing on SQLite, either way. SQLite can't express it on a
     * composite primary key, so ezcontentclass.id reads back without it. And DBAL reports every
     * single-column INTEGER PRIMARY KEY as autoincrement, so ezuser.contentobject_id reads back with
     * it. Leaving out composite keys alone would still report the latter.
     *
     * SQLite autoincrements only an INTEGER PRIMARY KEY, so DBAL creates every autoincremented column
     * as INTEGER, a BIGINT one such as ibexa_messenger_messages.id included, and reads it back as such.
     */
    private static function ignoreAutoincrementOnSqlite(
        Column $column,
        AbstractPlatform $platform
    ): void {
        if (!$platform instanceof SqlitePlatform) {
            return;
        }

        if ($column->getAutoincrement()) {
            $column->setType(Type::getType(Types::INTEGER));
        }

        $column->setAutoincrement(false);
    }

    /**
     * A string column longer than the platform's VARCHAR limit is created as a text one (a CLOB on
     * SQLite, where the limit is 4000), and read back as such.
     */
    private static function treatOverlongStringAsText(
        Column $column,
        AbstractPlatform $platform
    ): void {
        $length = $column->getLength();
        if (
            !$column->getType() instanceof StringType
            || $length === null
            || $length <= $platform->getVarcharMaxLength()
        ) {
            return;
        }

        $column->setType(Type::getType(Types::TEXT));
        $column->setLength(null);
    }

    /**
     * A datetimetz column is read back as a datetime one on platforms that declare both the same way.
     */
    private static function treatDateTimeTzAsDateTimeWithoutTimeZoneType(
        Column $column,
        AbstractPlatform $platform
    ): void {
        $type = $column->getType();
        if (
            !$type instanceof DateTimeTzType
            || $type instanceof DateTimeTzImmutableType
            || $platform->getDateTimeTzTypeDeclarationSQL([]) !== $platform->getDateTimeTypeDeclarationSQL([])
        ) {
            return;
        }

        $column->setType(Type::getType(Types::DATETIME_MUTABLE));
    }

    /**
     * An index's options can't be changed, so it's replaced by an index with the new ones.
     *
     * @param array<string, mixed> $options
     */
    private static function replaceIndexOptions(
        Table $table,
        Index $index,
        array $options
    ): void {
        $table->dropIndex($index->getName());
        if ($index->isUnique()) {
            $table->addUniqueIndex($index->getColumns(), $index->getName(), $options);
        } else {
            $table->addIndex($index->getColumns(), $index->getName(), $index->getFlags(), $options);
        }
    }
}
