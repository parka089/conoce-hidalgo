SET @logo_column_exists = (
    SELECT COUNT(*)
    FROM information_schema.columns
    WHERE table_schema = DATABASE()
      AND table_name = 'businesses'
      AND column_name = 'logo_path'
);

SET @logo_migration_sql = IF(
    @logo_column_exists = 0,
    'ALTER TABLE businesses ADD COLUMN logo_path VARCHAR(255) NULL',
    'SELECT 1'
);

PREPARE logo_migration FROM @logo_migration_sql;
EXECUTE logo_migration;
DEALLOCATE PREPARE logo_migration;
