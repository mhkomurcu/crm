<?php

declare(strict_types=1);

/**
 * Isolated PDO connection & auto-migrator for the central automotive catalog database (`weticaret_catalog`)
 * with dual-driver (PostgreSQL 16 + MySQL) support and compressed GIN fitment vectors.
 */
class CatalogDb
{
    private static ?PDO $pdo = null;
    private static bool $schemaChecked = false;
    private static string $driver = 'mysql';

    public static function driver(): string
    {
        if (self::$pdo === null) {
            global $config;
            $d = strtolower(trim((string) ($config['catalog_db']['driver'] ?? 'mysql')));
            return in_array($d, ['mysql', 'pgsql'], true) ? $d : 'mysql';
        }
        return self::$driver;
    }

    public static function isPgSql(): bool
    {
        return self::driver() === 'pgsql';
    }

    public static function quoteIdent(string $ident): string
    {
        $clean = str_replace(['`', '"'], '', $ident);
        return self::isPgSql() ? "\"{$clean}\"" : "`{$clean}`";
    }

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        global $config;
        $db = $config['catalog_db'] ?? [
            'driver' => 'mysql',
            'host' => $config['db']['host'] ?? '127.0.0.1',
            'port' => $config['db']['port'] ?? 3308,
            'database' => 'weticaret_catalog',
            'username' => $config['db']['username'] ?? 'root',
            'password' => $config['db']['password'] ?? '',
            'charset' => 'utf8mb4',
        ];

        $driver = strtolower(trim((string) ($db['driver'] ?? 'mysql')));
        self::$driver = in_array($driver, ['mysql', 'pgsql'], true) ? $driver : 'mysql';

        $dbName = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($db['database'] ?? 'weticaret_catalog')) ?: 'weticaret_catalog';
        $host = (string) ($db['host'] ?? '127.0.0.1');
        $user = (string) ($db['username'] ?? (self::$driver === 'pgsql' ? 'postgres' : 'root'));
        $pass = (string) ($db['password'] ?? '');

        if (self::$driver === 'pgsql') {
            $port = (int) ($db['port'] ?? 5432);
            $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $dbName);
            self::$pdo = new PDO($dsn, $user, $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } else {
            $port = (int) ($db['port'] ?? 3306);
            $charset = (string) ($db['charset'] ?? 'utf8mb4');
            $baseDsn = sprintf('mysql:host=%s;port=%d;charset=%s', $host, $port, $charset);
            try {
                $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbName, $charset);
                self::$pdo = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (PDOException) {
                $rootPdo = new PDO($baseDsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $rootPdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbName, $charset);
                self::$pdo = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            }
        }

        self::ensureSchema();
        return self::$pdo;
    }

    public static function resetConnection(): void
    {
        self::$pdo = null;
        self::$schemaChecked = false;
    }

    public static function fetch(string $sql, array $params = []): ?array
    {
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute($params);
            $row = $st->fetch();
            return $row === false ? null : $row;
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), '2006') || str_contains($e->getMessage(), '2013') || str_contains(strtolower($e->getMessage()), 'gone away')) {
                self::resetConnection();
                $st = self::pdo()->prepare($sql);
                $st->execute($params);
                $row = $st->fetch();
                return $row === false ? null : $row;
            }
            throw $e;
        }
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute($params);
            return $st->fetchAll();
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), '2006') || str_contains($e->getMessage(), '2013') || str_contains(strtolower($e->getMessage()), 'gone away')) {
                self::resetConnection();
                $st = self::pdo()->prepare($sql);
                $st->execute($params);
                return $st->fetchAll();
            }
            throw $e;
        }
    }

    public static function exec(string $sql, array $params = []): int
    {
        try {
            $st = self::pdo()->prepare($sql);
            $st->execute($params);
            return $st->rowCount();
        } catch (PDOException $e) {
            if (str_contains($e->getMessage(), '2006') || str_contains($e->getMessage(), '2013') || str_contains(strtolower($e->getMessage()), 'gone away')) {
                self::resetConnection();
                $st = self::pdo()->prepare($sql);
                $st->execute($params);
                return $st->rowCount();
            }
            throw $e;
        }
    }

    public static function lastInsertId(): int
    {
        return (int) self::pdo()->lastInsertId();
    }

    public static function insert(string $table, array $data, ?string $returningCol = 'id'): int
    {
        $cols = array_keys($data);
        $qt = self::quoteIdent($table);
        $colSql = implode(', ', array_map([self::class, 'quoteIdent'], $cols));
        $valSql = implode(', ', array_map(static fn (string $c): string => ":{$c}", $cols));

        if (self::isPgSql()) {
            if ($returningCol !== null && $returningCol !== '') {
                $ret = self::quoteIdent($returningCol);
                $row = self::fetch("INSERT INTO {$qt} ({$colSql}) VALUES ({$valSql}) RETURNING {$ret}", $data);
                return $row !== null && isset($row[$returningCol]) ? (int) $row[$returningCol] : 0;
            }
            self::exec("INSERT INTO {$qt} ({$colSql}) VALUES ({$valSql})", $data);
            return 0;
        }

        self::exec("INSERT INTO {$qt} ({$colSql}) VALUES ({$valSql})", $data);
        return self::lastInsertId();
    }

    public static function insertIgnore(string $table, array $data, array $conflictCols = []): int
    {
        $cols = array_keys($data);
        $qt = self::quoteIdent($table);
        $colSql = implode(', ', array_map([self::class, 'quoteIdent'], $cols));
        $valSql = implode(', ', array_map(static fn (string $c): string => ":{$c}", $cols));

        if (self::isPgSql()) {
            $cc = !empty($conflictCols)
                ? ' (' . implode(', ', array_map([self::class, 'quoteIdent'], $conflictCols)) . ')'
                : '';
            return self::exec("INSERT INTO {$qt} ({$colSql}) VALUES ({$valSql}) ON CONFLICT{$cc} DO NOTHING", $data);
        }

        return self::exec("INSERT IGNORE INTO {$qt} ({$colSql}) VALUES ({$valSql})", $data);
    }

    public static function upsert(string $table, array $data, array $conflictCols, ?array $updateCols = null): int
    {
        $cols = array_keys($data);
        $qt = self::quoteIdent($table);
        $colSql = implode(', ', array_map([self::class, 'quoteIdent'], $cols));
        $valSql = implode(', ', array_map(static fn (string $c): string => ":{$c}", $cols));

        if ($updateCols === null) {
            $updateCols = array_values(array_diff($cols, $conflictCols));
        }
        if (empty($updateCols)) {
            return self::insertIgnore($table, $data, $conflictCols);
        }

        if (self::isPgSql()) {
            $conflict = implode(', ', array_map([self::class, 'quoteIdent'], $conflictCols));
            $updates = implode(', ', array_map(
                static fn (string $c): string => self::quoteIdent($c) . ' = EXCLUDED.' . self::quoteIdent($c),
                $updateCols
            ));
            return self::exec("INSERT INTO {$qt} ({$colSql}) VALUES ({$valSql}) ON CONFLICT ({$conflict}) DO UPDATE SET {$updates}", $data);
        }

        $updates = implode(', ', array_map(
            static fn (string $c): string => self::quoteIdent($c) . ' = VALUES(' . self::quoteIdent($c) . ')',
            $updateCols
        ));
        return self::exec("INSERT INTO {$qt} ({$colSql}) VALUES ({$valSql}) ON DUPLICATE KEY UPDATE {$updates}", $data);
    }

    public static function bulkInsert(string $table, array $columns, array $rows, bool $ignore = false, int $chunkSize = 500): int
    {
        if (empty($columns) || empty($rows)) {
            return 0;
        }
        $qt = self::quoteIdent($table);
        $colSql = implode(', ', array_map([self::class, 'quoteIdent'], $columns));
        $rowPh = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        $affected = 0;
        foreach (array_chunk($rows, max(1, $chunkSize)) as $chunk) {
            $phs = implode(', ', array_fill(0, count($chunk), $rowPh));
            $params = [];
            foreach ($chunk as $r) {
                foreach ($columns as $c) {
                    $params[] = $r[$c] ?? null;
                }
            }
            if (self::isPgSql()) {
                $suffix = $ignore ? ' ON CONFLICT DO NOTHING' : '';
                $affected += self::exec("INSERT INTO {$qt} ({$colSql}) VALUES {$phs}{$suffix}", $params);
            } else {
                $verb = $ignore ? 'INSERT IGNORE INTO' : 'INSERT INTO';
                $affected += self::exec("{$verb} {$qt} ({$colSql}) VALUES {$phs}", $params);
            }
        }
        return $affected;
    }

    /**
     * Save/merge compressed vehicle_ids INT[] vector for a catalog product (PostgreSQL).
     *
     * @param int[] $vehicleIds
     * @param array<int, string> $notesByVehicleId
     */
    public static function syncFitmentVector(int $prodId, array $vehicleIds, array $notesByVehicleId = []): void
    {
        $uniqueIds = array_values(array_unique(array_filter(array_map('intval', $vehicleIds), static fn (int $v): bool => $v > 0)));
        if (empty($uniqueIds) || !self::isPgSql()) {
            return;
        }
        sort($uniqueIds, SORT_NUMERIC);
        $pgArr = '{' . implode(',', $uniqueIds) . '}';
        $notesJson = !empty($notesByVehicleId)
            ? json_encode($notesByVehicleId, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;

        self::exec(
            'INSERT INTO catalog_product_fitment_vectors (catalog_product_id, vehicle_ids, vehicle_brands, fitment_notes, updated_at)
             VALUES (
                :pid,
                :vids::int[],
                COALESCE((SELECT ARRAY(SELECT DISTINCT v.brand FROM catalog_vehicles v WHERE v.id = ANY(:vids2::int[]))), \'{}\'::text[]),
                :notes::jsonb,
                NOW()
             )
             ON CONFLICT (catalog_product_id) DO UPDATE SET
                vehicle_ids = (SELECT ARRAY(SELECT DISTINCT unnest(catalog_product_fitment_vectors.vehicle_ids || EXCLUDED.vehicle_ids) ORDER BY 1)),
                vehicle_brands = (SELECT ARRAY(SELECT DISTINCT unnest(catalog_product_fitment_vectors.vehicle_brands || EXCLUDED.vehicle_brands) ORDER BY 1)),
                fitment_notes = COALESCE(catalog_product_fitment_vectors.fitment_notes, \'{}\'::jsonb) || COALESCE(EXCLUDED.fitment_notes, \'{}\'::jsonb),
                updated_at = NOW()',
            ['pid' => $prodId, 'vids' => $pgArr, 'vids2' => $pgArr, 'notes' => $notesJson]
        );
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $sets = [];
        $params = [];
        foreach ($data as $k => $v) {
            $pk = '_set_' . $k;
            $sets[] = self::quoteIdent((string) $k) . " = :{$pk}";
            $params[$pk] = $v;
        }
        $qt = self::quoteIdent($table);
        return self::exec("UPDATE {$qt} SET " . implode(', ', $sets) . " WHERE {$where}", array_merge($params, $whereParams));
    }

    public static function delete(string $table, string $where, array $params = []): int
    {
        $qt = self::quoteIdent($table);
        return self::exec("DELETE FROM {$qt} WHERE {$where}", $params);
    }

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked || !(self::$pdo instanceof PDO)) {
            return;
        }
        self::$schemaChecked = true;

        $pdo = self::$pdo;

        if (self::isPgSql()) {
            $pdo->exec('CREATE EXTENSION IF NOT EXISTS pg_trgm;');
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS "catalog_vehicles" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "brand" VARCHAR(80) NOT NULL DEFAULT \'\',
                    "series" VARCHAR(100) NOT NULL DEFAULT \'\',
                    "year" INTEGER NOT NULL DEFAULT 0,
                    "model_body" VARCHAR(150) NOT NULL DEFAULT \'\',
                    "transmission" VARCHAR(100) NOT NULL DEFAULT \'\',
                    "engine" VARCHAR(150) NOT NULL DEFAULT \'\',
                    "trim_package" VARCHAR(150) NOT NULL DEFAULT \'\',
                    "signature_hash" CHAR(40) NOT NULL DEFAULT \'\',
                    "ext_brand_id" VARCHAR(32) NOT NULL DEFAULT \'\',
                    "ext_series_slug" VARCHAR(100) NOT NULL DEFAULT \'\',
                    "ext_model_key" VARCHAR(120) NOT NULL DEFAULT \'\',
                    "ext_car_id" VARCHAR(64) NOT NULL DEFAULT \'\',
                    "image_url" VARCHAR(500) NOT NULL DEFAULT \'\',
                    "created_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    "updated_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE UNIQUE INDEX IF NOT EXISTS "uq_cv_ext" ON "catalog_vehicles" ("ext_car_id", "year", "ext_series_slug");
                CREATE INDEX IF NOT EXISTS "idx_cv_sig" ON "catalog_vehicles" ("signature_hash");
                CREATE INDEX IF NOT EXISTS "idx_cv_brand_series" ON "catalog_vehicles" ("brand", "series", "year");
                CREATE INDEX IF NOT EXISTS "idx_cv_ext_brand" ON "catalog_vehicles" ("ext_brand_id", "ext_series_slug");

                CREATE TABLE IF NOT EXISTS "catalog_products" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "source_url" VARCHAR(500) NOT NULL,
                    "source_sku" VARCHAR(120) NOT NULL DEFAULT \'\',
                    "brand_name" VARCHAR(120) NOT NULL DEFAULT \'\',
                    "main_category" VARCHAR(160) NOT NULL DEFAULT \'\',
                    "sub_category" VARCHAR(160) NOT NULL DEFAULT \'\',
                    "equivalence_group" VARCHAR(120) NOT NULL DEFAULT \'\',
                    "raw_title" VARCHAR(255) NOT NULL DEFAULT \'\',
                    "supplier_desc" TEXT NULL,
                    "normalized_title" VARCHAR(255) NOT NULL DEFAULT \'\',
                    "slug" VARCHAR(191) NOT NULL DEFAULT \'\',
                    "short_description" TEXT NULL,
                    "description_html" TEXT NULL,
                    "meta_title" VARCHAR(190) NULL,
                    "meta_description" VARCHAR(320) NULL,
                    "tags" TEXT NULL,
                    "source_price_gross" NUMERIC(12,2) NOT NULL DEFAULT 0.00,
                    "source_price_net" NUMERIC(12,2) NOT NULL DEFAULT 0.00,
                    "vat_rate" NUMERIC(5,2) NOT NULL DEFAULT 20.00,
                    "source_in_stock" SMALLINT NOT NULL DEFAULT 0,
                    "weight_kg" NUMERIC(8,3) NULL,
                    "desi" NUMERIC(8,2) NOT NULL DEFAULT 2.00,
                    "specs_json" JSONB NULL,
                    "images_json" JSONB NULL,
                    "local_images_json" JSONB NULL,
                    "source_hash" CHAR(40) NOT NULL DEFAULT \'\',
                    "price_updated_at" TIMESTAMP NULL,
                    "created_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    "updated_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE UNIQUE INDEX IF NOT EXISTS "uq_cp_url" ON "catalog_products" ("source_url");
                CREATE INDEX IF NOT EXISTS "idx_cp_sku_brand" ON "catalog_products" ("source_sku", "brand_name");
                CREATE INDEX IF NOT EXISTS "idx_cp_brand" ON "catalog_products" ("brand_name");
                CREATE INDEX IF NOT EXISTS "idx_cp_cat" ON "catalog_products" ("main_category", "sub_category");
                CREATE INDEX IF NOT EXISTS "idx_cp_title_trgm" ON "catalog_products" USING GIN ("normalized_title" gin_trgm_ops);

                CREATE TABLE IF NOT EXISTS "catalog_product_oems" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "catalog_product_id" BIGINT NOT NULL,
                    "oem_code" VARCHAR(120) NOT NULL,
                    "normalized_oem" VARCHAR(120) NOT NULL,
                    "code_type" VARCHAR(32) NOT NULL DEFAULT \'oem\',
                    "oem_brand" VARCHAR(100) NOT NULL DEFAULT \'\'
                );
                CREATE UNIQUE INDEX IF NOT EXISTS "uq_cpo_prod_oem" ON "catalog_product_oems" ("catalog_product_id", "normalized_oem", "code_type");
                CREATE INDEX IF NOT EXISTS "idx_cpo_norm" ON "catalog_product_oems" ("normalized_oem");

                CREATE TABLE IF NOT EXISTS "catalog_product_fitment_vectors" (
                    "catalog_product_id" BIGINT PRIMARY KEY,
                    "vehicle_ids" INT[] NOT NULL DEFAULT \'{}\',
                    "vehicle_brands" TEXT[] NOT NULL DEFAULT \'{}\',
                    "fitment_notes" JSONB NULL,
                    "updated_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS "idx_cpfv_vehicle_ids_gin" ON "catalog_product_fitment_vectors" USING GIN ("vehicle_ids");
                CREATE INDEX IF NOT EXISTS "idx_cpfv_brands_gin" ON "catalog_product_fitment_vectors" USING GIN ("vehicle_brands");

                CREATE TABLE IF NOT EXISTS "catalog_product_fitments" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "catalog_product_id" BIGINT NOT NULL,
                    "catalog_vehicle_id" BIGINT NULL,
                    "vehicle_brand" VARCHAR(100) NOT NULL DEFAULT \'\',
                    "vehicle_model" VARCHAR(180) NOT NULL DEFAULT \'\',
                    "year_from" INTEGER NULL,
                    "year_to" INTEGER NULL,
                    "engine_info" VARCHAR(190) NOT NULL DEFAULT \'\',
                    "body_type" VARCHAR(100) NOT NULL DEFAULT \'\',
                    "notes" VARCHAR(190) NOT NULL DEFAULT \'\'
                );
                CREATE INDEX IF NOT EXISTS "idx_cpf_prod" ON "catalog_product_fitments" ("catalog_product_id");
                CREATE INDEX IF NOT EXISTS "idx_cpf_veh" ON "catalog_product_fitments" ("catalog_vehicle_id");

                CREATE TABLE IF NOT EXISTS "catalog_queue" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "url" VARCHAR(500) NOT NULL,
                    "main_category" VARCHAR(160) NOT NULL DEFAULT \'\',
                    "sub_category" VARCHAR(160) NOT NULL DEFAULT \'\',
                    "ext_brand_id" VARCHAR(32) NOT NULL DEFAULT \'\',
                    "ext_series_slug" VARCHAR(100) NOT NULL DEFAULT \'\',
                    "ext_car_id" VARCHAR(64) NOT NULL DEFAULT \'\',
                    "status" VARCHAR(32) NOT NULL DEFAULT \'pending\',
                    "catalog_product_id" BIGINT NULL,
                    "attempts" SMALLINT NOT NULL DEFAULT 0,
                    "locked_by" VARCHAR(64) NULL,
                    "locked_at" TIMESTAMP NULL,
                    "last_error" VARCHAR(500) NULL,
                    "created_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    "updated_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE UNIQUE INDEX IF NOT EXISTS "uq_cq_url" ON "catalog_queue" ("url");
                CREATE INDEX IF NOT EXISTS "idx_cq_status_lock" ON "catalog_queue" ("status", "locked_at");

                CREATE TABLE IF NOT EXISTS "catalog_runs" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "run_type" VARCHAR(32) NOT NULL,
                    "status" VARCHAR(32) NOT NULL DEFAULT \'completed\',
                    "processed_count" INTEGER NOT NULL DEFAULT 0,
                    "success_count" INTEGER NOT NULL DEFAULT 0,
                    "error_count" INTEGER NOT NULL DEFAULT 0,
                    "summary" VARCHAR(500) NOT NULL DEFAULT \'\',
                    "meta_json" JSONB NULL,
                    "started_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    "finished_at" TIMESTAMP NULL
                );

                CREATE TABLE IF NOT EXISTS "catalog_page_cursors" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "subcat_path" VARCHAR(255) NOT NULL,
                    "ext_car_id" VARCHAR(64) NOT NULL,
                    "year" INTEGER NOT NULL,
                    "found_count" INTEGER NOT NULL DEFAULT 0,
                    "scanned_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE UNIQUE INDEX IF NOT EXISTS "uq_cpc_cursor" ON "catalog_page_cursors" ("subcat_path", "ext_car_id", "year");

                CREATE TABLE IF NOT EXISTS "catalog_seo_dictionary" (
                    "id" BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                    "rule_type" VARCHAR(32) NOT NULL DEFAULT \'word\',
                    "source_key" VARCHAR(160) NOT NULL,
                    "replacement" VARCHAR(190) NOT NULL,
                    "priority" INTEGER NOT NULL DEFAULT 100,
                    "is_active" SMALLINT NOT NULL DEFAULT 1,
                    "created_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    "updated_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE UNIQUE INDEX IF NOT EXISTS "uq_csd_rule" ON "catalog_seo_dictionary" ("rule_type", "source_key");

                CREATE TABLE IF NOT EXISTS "catalog_settings" (
                    "setting_key" VARCHAR(100) PRIMARY KEY,
                    "setting_value" TEXT NULL,
                    "updated_at" TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
            ');
        } else {
            // Legacy MySQL schema creation preserved for backward compatibility
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `catalog_vehicles` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `brand` VARCHAR(80) NOT NULL,
                    `series` VARCHAR(100) NOT NULL,
                    `year` SMALLINT UNSIGNED NOT NULL,
                    `model_body` VARCHAR(150) NOT NULL,
                    `transmission` VARCHAR(100) NOT NULL DEFAULT '',
                    `engine` VARCHAR(150) NOT NULL DEFAULT '',
                    `trim_package` VARCHAR(150) NOT NULL DEFAULT '',
                    `signature_hash` CHAR(40) NOT NULL,
                    `ext_brand_id` VARCHAR(32) NOT NULL DEFAULT '',
                    `ext_series_slug` VARCHAR(100) NOT NULL DEFAULT '',
                    `ext_model_key` VARCHAR(120) NOT NULL DEFAULT '',
                    `ext_car_id` VARCHAR(64) NOT NULL DEFAULT '',
                    `image_url` VARCHAR(500) NOT NULL DEFAULT '',
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    UNIQUE KEY `uq_cv_ext` (`ext_car_id`, `year`, `ext_series_slug`),
                    INDEX `idx_cv_sig` (`signature_hash`),
                    INDEX `idx_cv_brand_series` (`brand`, `series`, `year`),
                    INDEX `idx_cv_ext_brand` (`ext_brand_id`, `ext_series_slug`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }

        // CRM DB (MySQL): Tenant brand/series requests & approved grants
        if (function_exists('crm_pdo')) {
            $crmPdo = crm_pdo();
            $crmPdo->exec("
                CREATE TABLE IF NOT EXISTS `crm_catalog_requests` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `tenant_id` INT UNSIGNED NOT NULL,
                    `domain` VARCHAR(190) NOT NULL DEFAULT '',
                    `brand` VARCHAR(100) NOT NULL,
                    `series` VARCHAR(120) NOT NULL DEFAULT '*',
                    `customer_note` VARCHAR(500) NOT NULL DEFAULT '',
                    `admin_note` VARCHAR(500) NOT NULL DEFAULT '',
                    `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    INDEX `idx_ccr_tenant_status` (`tenant_id`, `status`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");

            $crmPdo->exec("
                CREATE TABLE IF NOT EXISTS `crm_catalog_grants` (
                    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    `tenant_id` INT UNSIGNED NOT NULL,
                    `brand` VARCHAR(100) NOT NULL,
                    `series` VARCHAR(120) NOT NULL DEFAULT '*',
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_at` DATETIME NOT NULL,
                    UNIQUE KEY `uq_ccg_grant` (`tenant_id`, `brand`, `series`),
                    INDEX `idx_ccg_tenant` (`tenant_id`, `is_active`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ");
        }
    }
}
