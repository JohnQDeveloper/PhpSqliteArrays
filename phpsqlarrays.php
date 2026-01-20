<?php
/**
 * PhpSqlArrays - Query arrays, CSV, and JSON files using SQL via SQLite
 *
 * Similar to Laravel's Sushi package, but works with the DAL class pattern.
 * Supports caching to a SQLite file or using in-memory tables.
 */

require_once __DIR__ . '/sqlitedal.php';

class phpsqlarrays {
    private $dal;
    private $cacheDir;
    private $useCache;
    private $tables = [];

    /**
     * @param string|null $cacheDir Directory to store SQLite cache files (null for memory-only)
     * @param bool $useCache Whether to use file-based caching (false = memory tables only)
     */
    public function __construct(?string $cacheDir = null, bool $useCache = true) {
        $this->cacheDir = $cacheDir;
        $this->useCache = $useCache && $cacheDir !== null;

        if ($this->useCache && $cacheDir && !is_dir($cacheDir)) {
            mkdir($cacheDir, 0755, true);
        }

        $this->initializeDatabase();
    }

    /**
     * Initialize the SQLite database connection
     */
    private function initializeDatabase(): void {
        // Check if PDO SQLite driver is available
        if (!in_array('sqlite', PDO::getAvailableDrivers())) {
            throw new RuntimeException(
                "PDO SQLite driver is not installed. " .
                "Please install the php-sqlite3 package:\n" .
                "  Ubuntu/Debian: sudo apt-get install php-sqlite3\n" .
                "  CentOS/RHEL: sudo yum install php-pdo php-sqlite\n" .
                "  macOS (Homebrew): brew install php (SQLite included by default)"
            );
        }

        if ($this->useCache && $this->cacheDir) {
            $dbPath = rtrim($this->cacheDir, '/') . '/array_dal_cache.sqlite';
            $pdo = new PDO("sqlite:$dbPath");
        } else {
            // In-memory database
            $pdo = new PDO("sqlite::memory:");
        }

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->dal = new sqlitedal($pdo);
    }

    /**
     * Get the underlying DAL instance for direct SQL queries
     */
    public function getDAL(): sqlitedal {
        return $this->dal;
    }

    /**
     * Register a table from an array of rows
     *
     * @param string $tableName Name of the table to create
     * @param array $rows Array of associative arrays (rows)
     * @param array|null $schema Optional schema definition ['column' => 'type']
     * @param string|null $sourceFile Optional source file path for cache invalidation
     * @return self
     */
    public function fromArray(string $tableName, array $rows, ?array $schema = null, ?string $sourceFile = null): self {
        if ($this->shouldRebuildCache($tableName, $sourceFile)) {
            $this->createTable($tableName, $rows, $schema);
            $this->updateCacheTimestamp($tableName, $sourceFile);
        }

        $this->tables[$tableName] = true;
        return $this;
    }

    /**
     * Register a table from a CSV file
     *
     * @param string $tableName Name of the table to create
     * @param string $csvPath Path to the CSV file
     * @param array|null $schema Optional schema definition
     * @param bool $hasHeader Whether the CSV has a header row (default: true)
     * @param string $delimiter CSV delimiter (default: ',')
     * @return self
     */
    public function fromCSV(string $tableName, string $csvPath, ?array $schema = null, bool $hasHeader = true, string $delimiter = ','): self {
        if (!file_exists($csvPath)) {
            throw new InvalidArgumentException("CSV file not found: $csvPath");
        }

        if ($this->shouldRebuildCache($tableName, $csvPath)) {
            $rows = $this->parseCSV($csvPath, $hasHeader, $delimiter);
            $this->createTable($tableName, $rows, $schema);
            $this->updateCacheTimestamp($tableName, $csvPath);
        }

        $this->tables[$tableName] = true;
        return $this;
    }

    /**
     * Register a table from a JSON file
     *
     * @param string $tableName Name of the table to create
     * @param string $jsonPath Path to the JSON file
     * @param array|null $schema Optional schema definition
     * @param string|null $jsonPath JSON path expression to extract rows (e.g., 'data.items')
     * @return self
     */
    public function fromJSON(string $tableName, string $jsonPath, ?array $schema = null, ?string $dataPath = null): self {
        if (!file_exists($jsonPath)) {
            throw new InvalidArgumentException("JSON file not found: $jsonPath");
        }

        if ($this->shouldRebuildCache($tableName, $jsonPath)) {
            $rows = $this->parseJSON($jsonPath, $dataPath);
            $this->createTable($tableName, $rows, $schema);
            $this->updateCacheTimestamp($tableName, $jsonPath);
        }

        $this->tables[$tableName] = true;
        return $this;
    }

    /**
     * Parse a CSV file into an array of rows
     */
    private function parseCSV(string $path, bool $hasHeader, string $delimiter): array {
        $rows = [];
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException("Failed to open CSV file: $path");
        }

        $headers = null;
        $lineNumber = 0;

        while (($data = fgetcsv($handle, 0, $delimiter)) !== false) {
            $lineNumber++;

            if ($hasHeader && $headers === null) {
                $headers = array_map('trim', $data);
                continue;
            }

            if ($headers === null) {
                // Generate column names if no header
                $headers = array_map(fn($i) => "col_$i", range(0, count($data) - 1));
            }

            // Ensure row has same number of columns as headers
            $row = [];
            foreach ($headers as $i => $header) {
                $row[$header] = $data[$i] ?? null;
            }
            $rows[] = $row;
        }

        fclose($handle);
        return $rows;
    }

    /**
     * Parse a JSON file into an array of rows
     */
    private function parseJSON(string $path, ?string $dataPath): array {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Failed to read JSON file: $path");
        }

        $data = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("Invalid JSON in file: $path - " . json_last_error_msg());
        }

        // Navigate to nested path if specified
        if ($dataPath !== null) {
            $parts = explode('.', $dataPath);
            foreach ($parts as $part) {
                if (!isset($data[$part])) {
                    throw new RuntimeException("JSON path not found: $dataPath");
                }
                $data = $data[$part];
            }
        }

        if (!is_array($data)) {
            throw new RuntimeException("JSON data must be an array of objects");
        }

        // Flatten nested objects if needed
        return array_map(function($row) {
            if (!is_array($row)) {
                return ['value' => $row];
            }
            return $this->flattenRow($row);
        }, $data);
    }

    /**
     * Flatten nested arrays in a row (converts nested objects to JSON strings)
     */
    private function flattenRow(array $row, string $prefix = ''): array {
        $result = [];
        foreach ($row as $key => $value) {
            $newKey = $prefix ? "{$prefix}_{$key}" : $key;
            if (is_array($value)) {
                // Store nested arrays as JSON strings
                $result[$newKey] = json_encode($value);
            } else {
                $result[$newKey] = $value;
            }
        }
        return $result;
    }

    /**
     * Create a table and populate it with data
     */
    private function createTable(string $tableName, array $rows, ?array $schema): void {
        // Drop existing table
        $this->dal->w("DROP TABLE IF EXISTS " . $this->escapeIdentifier($tableName));

        if (empty($rows)) {
            if ($schema === null) {
                throw new InvalidArgumentException("Cannot create table from empty array without schema");
            }
            // Create empty table with schema
            $this->createTableFromSchema($tableName, $schema);
            return;
        }

        // Infer schema from first row if not provided
        $firstRow = reset($rows);
        $columns = array_keys($firstRow);

        // Build CREATE TABLE statement
        $columnDefs = [];
        foreach ($columns as $column) {
            $type = $this->inferType($column, $firstRow[$column], $schema);
            $columnDefs[] = $this->escapeIdentifier($column) . " $type";
        }

        $sql = "CREATE TABLE " . $this->escapeIdentifier($tableName) . " (" . implode(", ", $columnDefs) . ")";
        $this->dal->w($sql);

        // Insert data in chunks
        $chunkSize = 100;
        $chunks = array_chunk($rows, $chunkSize);

        foreach ($chunks as $chunk) {
            $this->insertRows($tableName, $columns, $chunk);
        }
    }

    /**
     * Create an empty table from schema definition
     */
    private function createTableFromSchema(string $tableName, array $schema): void {
        $columnDefs = [];
        foreach ($schema as $column => $type) {
            $sqlType = $this->mapType($type);
            $columnDefs[] = $this->escapeIdentifier($column) . " $sqlType";
        }

        $sql = "CREATE TABLE " . $this->escapeIdentifier($tableName) . " (" . implode(", ", $columnDefs) . ")";
        $this->dal->w($sql);
    }

    /**
     * Insert rows into a table
     */
    private function insertRows(string $tableName, array $columns, array $rows): void {
        if (empty($rows)) return;

        $escapedColumns = array_map([$this, 'escapeIdentifier'], $columns);
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';

        $sql = "INSERT INTO " . $this->escapeIdentifier($tableName) .
               " (" . implode(', ', $escapedColumns) . ") VALUES $placeholders";

        foreach ($rows as $row) {
            $values = [];
            foreach ($columns as $col) {
                $value = $row[$col] ?? null;
                // Convert booleans to integers for SQLite
                if (is_bool($value)) {
                    $value = $value ? 1 : 0;
                }
                $values[] = $value;
            }
            $this->dal->w($sql, $values);
        }
    }

    /**
     * Infer SQLite type from value
     */
    private function inferType(string $column, $value, ?array $schema): string {
        // Use provided schema if available
        if ($schema !== null && isset($schema[$column])) {
            return $this->mapType($schema[$column]);
        }

        // Auto-detect type
        if ($value === null) {
            return 'TEXT';
        }
        if (is_int($value)) {
            return 'INTEGER';
        }
        if (is_float($value)) {
            return 'REAL';
        }
        if (is_bool($value)) {
            return 'INTEGER';
        }
        if (is_numeric($value)) {
            if (strpos($value, '.') !== false) {
                return 'REAL';
            }
            return 'INTEGER';
        }

        return 'TEXT';
    }

    /**
     * Map user-friendly type names to SQLite types
     */
    private function mapType(string $type): string {
        $typeMap = [
            'int' => 'INTEGER',
            'integer' => 'INTEGER',
            'float' => 'REAL',
            'double' => 'REAL',
            'real' => 'REAL',
            'decimal' => 'REAL',
            'bool' => 'INTEGER',
            'boolean' => 'INTEGER',
            'string' => 'TEXT',
            'text' => 'TEXT',
            'blob' => 'BLOB',
            'datetime' => 'TEXT',
            'date' => 'TEXT',
            'time' => 'TEXT',
            'json' => 'TEXT',
        ];

        return $typeMap[strtolower($type)] ?? 'TEXT';
    }

    /**
     * Escape a SQL identifier
     */
    private function escapeIdentifier(string $identifier): string {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Check if cache needs to be rebuilt
     */
    private function shouldRebuildCache(string $tableName, ?string $sourceFile): bool {
        if (!$this->useCache) {
            return true; // Always rebuild for memory tables
        }

        // Check if table exists
        $result = $this->dal->r(
            "SELECT name FROM sqlite_master WHERE type='table' AND name=?",
            [$tableName]
        );

        if (empty($result)) {
            return true;
        }

        // Check cache metadata
        $this->ensureCacheMetaTable();

        $meta = $this->dal->r(
            "SELECT source_mtime FROM _array_dal_cache WHERE table_name = ?",
            [$tableName]
        );

        if (empty($meta)) {
            return true;
        }

        // If source file provided, check if it's been modified
        if ($sourceFile !== null && file_exists($sourceFile)) {
            $currentMtime = filemtime($sourceFile);
            if ($currentMtime > $meta[0]['source_mtime']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Update cache timestamp for a table
     */
    private function updateCacheTimestamp(string $tableName, ?string $sourceFile): void {
        if (!$this->useCache) {
            return;
        }

        $this->ensureCacheMetaTable();

        $mtime = $sourceFile !== null && file_exists($sourceFile)
            ? filemtime($sourceFile)
            : time();

        // Upsert cache metadata
        $this->dal->w(
            "INSERT OR REPLACE INTO _array_dal_cache (table_name, source_mtime, created_at) VALUES (?, ?, ?)",
            [$tableName, $mtime, time()]
        );
    }

    /**
     * Ensure cache metadata table exists
     */
    private function ensureCacheMetaTable(): void {
        $this->dal->w("
            CREATE TABLE IF NOT EXISTS _array_dal_cache (
                table_name TEXT PRIMARY KEY,
                source_mtime INTEGER,
                created_at INTEGER
            )
        ");
    }

    /**
     * Clear all cached tables
     */
    public function clearCache(): void {
        foreach ($this->tables as $tableName => $_) {
            $this->dal->w("DROP TABLE IF EXISTS " . $this->escapeIdentifier($tableName));
        }
        $this->dal->w("DROP TABLE IF EXISTS _array_dal_cache");
        $this->tables = [];
    }

    /**
     * Drop a specific table
     */
    public function dropTable(string $tableName): void {
        $this->dal->w("DROP TABLE IF EXISTS " . $this->escapeIdentifier($tableName));
        unset($this->tables[$tableName]);
    }

    // ========================================
    // DAL-compatible query methods
    // ========================================

    /**
     * Execute a read query (SELECT)
     */
    public function r(string $query, ?array $preparedArray = null, int $fetchMode = PDO::FETCH_ASSOC) {
        return $this->dal->r($query, $preparedArray, $fetchMode);
    }

    /**
     * Execute a read query (alias for r)
     */
    public function read(string $query, ?array $preparedArray = null, int $fetchMode = PDO::FETCH_ASSOC) {
        return $this->dal->read($query, $preparedArray, $fetchMode);
    }

    /**
     * Execute a write query (INSERT, UPDATE, DELETE)
     */
    public function w(string $query, ?array $preparedArray = null): bool {
        return $this->dal->w($query, $preparedArray);
    }

    /**
     * Execute a write query (alias for w)
     */
    public function write(string $query, ?array $preparedArray = null): bool {
        return $this->dal->write($query, $preparedArray);
    }

    /**
     * Get rows affected by last write operation
     */
    public function rows_affected(): int {
        return $this->dal->rows_affected();
    }

    /**
     * Get all rows from a table
     */
    public function all(string $tableName): array {
        return $this->dal->r("SELECT * FROM " . $this->escapeIdentifier($tableName));
    }

    /**
     * Find a row by ID
     */
    public function find(string $tableName, $id, string $idColumn = 'id') {
        $result = $this->dal->r(
            "SELECT * FROM " . $this->escapeIdentifier($tableName) .
            " WHERE " . $this->escapeIdentifier($idColumn) . " = ? LIMIT 1",
            [$id]
        );
        return $result[0] ?? null;
    }

    /**
     * Find rows by a column value
     */
    public function where(string $tableName, string $column, $value): array {
        return $this->dal->r(
            "SELECT * FROM " . $this->escapeIdentifier($tableName) .
            " WHERE " . $this->escapeIdentifier($column) . " = ?",
            [$value]
        );
    }

    /**
     * Get first row matching criteria
     */
    public function first(string $tableName, ?string $column = null, $value = null) {
        if ($column !== null) {
            $result = $this->dal->r(
                "SELECT * FROM " . $this->escapeIdentifier($tableName) .
                " WHERE " . $this->escapeIdentifier($column) . " = ? LIMIT 1",
                [$value]
            );
        } else {
            $result = $this->dal->r(
                "SELECT * FROM " . $this->escapeIdentifier($tableName) . " LIMIT 1"
            );
        }
        return $result[0] ?? null;
    }

    /**
     * Count rows in a table
     */
    public function count(string $tableName, ?string $column = null, $value = null): int {
        if ($column !== null) {
            $result = $this->dal->r(
                "SELECT COUNT(*) as cnt FROM " . $this->escapeIdentifier($tableName) .
                " WHERE " . $this->escapeIdentifier($column) . " = ?",
                [$value]
            );
        } else {
            $result = $this->dal->r(
                "SELECT COUNT(*) as cnt FROM " . $this->escapeIdentifier($tableName)
            );
        }
        return (int)($result[0]['cnt'] ?? 0);
    }

    /**
     * Get list of registered tables
     */
    public function getTables(): array {
        return array_keys($this->tables);
    }

    /**
     * Check if a table exists
     */
    public function tableExists(string $tableName): bool {
        $result = $this->dal->r(
            "SELECT name FROM sqlite_master WHERE type='table' AND name=?",
            [$tableName]
        );
        return !empty($result);
    }

    /**
     * Get table schema
     */
    public function getSchema(string $tableName): array {
        return $this->dal->r("PRAGMA table_info(" . $this->escapeIdentifier($tableName) . ")");
    }
}
