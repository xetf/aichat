<?php
/**
 * @file migrate.php
 * @brief 数据库迁移执行器 - 扫描并执行待执行的迁移脚本
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 使用方式：
 *   php api/migrate.php                    # 使用默认配置
 *   php api/migrate.php --database=test.db  # 指定测试数据库
 *   php api/migrate.php --rollback         # 回滚最后一个迁移
 *   php api/migrate.php --status           # 查看迁移状态
 */

// 加载 bootstrap
require_once __DIR__ . '/bootstrap.php';

// ============================================
// 命令行参数解析
// ============================================

$options = getopt('', ['database:', 'rollback', 'status', 'help']);

if (isset($options['help'])) {
    echo <<<HELP
数据库迁移工具

用法:
  php api/migrate.php [选项]

选项:
  --database=PATH   指定数据库文件路径（默认使用 .env 中的 DB_PATH）
  --rollback        回滚最后一个已执行的迁移
  --status          显示当前迁移状态
  --help            显示此帮助信息

示例:
  php api/migrate.php                     # 执行所有待执行的迁移
  php api/migrate.php --status            # 查看迁移状态
  php api/migrate.php --database=test.db  # 对测试库执行迁移
  php api/migrate.php --rollback          # 回滚最后一个迁移

HELP;
    exit(0);
}

// ============================================
// 迁移执行器类
// ============================================

class MigrationRunner
{
    /** @var string 迁移目录路径 */
    private string $migrationDir;

    /** @var PDO 数据库连接 */
    private PDO $pdo;

    /**
     * 构造函数
     *
     * @param string $dbPath 数据库文件路径
     */
    public function __construct(string $dbPath) {
        // 确保数据库目录存在
        $dbDir = dirname($dbPath);
        if (!is_dir($dbDir)) {
            mkdir($dbDir, 0755, true);
        }

        // 创建PDO连接（自动创建不存在的数据库文件）
        $this->pdo = new PDO('sqlite:' . $dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        // 启用WAL模式提高并发性能
        $this->pdo->exec('PRAGMA journal_mode=WAL');
        $this->pdo->exec('PRAGMA busy_timeout=5000');
        $this->pdo->exec('PRAGMA foreign_keys=ON');

        // 迁移脚本目录
        $this->migrationDir = __DIR__ . '/migrations';
    }

    /**
     * 执行所有待处理的迁移
     *
     * @return array 执行结果 ['executed' => [...], 'skipped' => [...]]
     */
    public function run(): array {
        $result = [
            'executed' => [],
            'skipped'  => []
        ];

        // 确保schema_migrations表存在
        $this->ensureMigrationsTable();

        // 获取所有迁移文件并排序
        $migrations = $this->getPendingMigrations();

        if (empty($migrations)) {
            echo "✅ 所有迁移已是最新状态。\n";
            return $result;
        }

        echo "📦 发现 " . count($migrations) . " 个待执行的迁移：\n\n";

        foreach ($migrations as $file => $name) {
            echo "  → 正在执行: {$name} ... ";

            try {
                $this->executeMigration($file, $name);
                echo "✅ 完成\n";
                $result['executed'][] = $name;
            } catch (Exception $e) {
                echo "❌ 失败: " . $e->getMessage() . "\n";
                throw new RuntimeException("迁移 {$name} 执行失败: " . $e->getMessage());
            }
        }

        echo "\n✅ 全部迁移执行完成！共执行 " . count($result['executed']) . " 个迁移。\n";
        return $result;
    }

    /**
     * 回滚最后一个已执行的迁移
     */
    public function rollback(): void {
        $lastMigration = $this->getLastExecutedMigration();

        if ($lastMigration === null) {
            echo "⚠️ 没有可以回滚的迁移。\n";
            return;
        }

        $file = $this->migrationDir . '/' . $lastMigration . '.php';
        if (!file_exists($file)) {
            throw new RuntimeException("迁移文件不存在: {$file}");
        }

        echo "🔄 正在回滚: {$lastMigration} ... ";

        try {
            $migration = require $file;

            // 在事务中执行回滚
            $this->pdo->beginTransaction();
            $migration->down($this->pdo);
            // 从迁移记录中删除
            $stmt = $this->pdo->prepare('DELETE FROM schema_migrations WHERE migration_name = :name');
            $stmt->execute(['name' => $lastMigration]);
            $this->pdo->commit();

            echo "✅ 回滚完成\n";

        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw new RuntimeException("回滚失败: " . $e->getMessage());
        }
    }

    /**
     * 显示迁移状态
     */
    public function status(): void {
        $this->ensureMigrationsTable();

        $allFiles = glob($this->migrationDir . '/*.php');
        $executed = [];

        $stmt = $this->pdo->query('SELECT migration_name, executed_at FROM schema_migrations ORDER BY id');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $executed[$row['migration_name']] = $row['executed_at'];
        }

        echo "\n📊 迁移状态:\n\n";
        echo str_pad('迁移名称', 50) . str_pad('状态', 12) . "执行时间\n";
        echo str_repeat('-', 80) . "\n";

        foreach ($allFiles as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $isExecuted = isset($executed[$name]);

            echo str_pad($name, 50);
            echo $isExecuted
                ? str_pad('✅ 已执行', 12) . $executed[$name]
                : str_pad('⏳ 待执行', 12) . '-';
            echo "\n";
        }

        $total = count($allFiles);
        $done = count($executed);
        $pending = $total - $done;

        echo "\n总计: {$total} | 已执行: {$done} | 待执行: {$pending}\n";
    }

    /**
     * 确保schema_migrations表存在
     */
    private function ensureMigrationsTable(): void {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS schema_migrations (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                migration_name TEXT NOT NULL UNIQUE,
                executed_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    /**
     * 获取所有待执行的迁移
     *
     * @return array 文件名 => 迁移名 的映射
     */
    private function getPendingMigrations(): array {
        $allFiles = glob($this->migrationDir . '/*.php');
        
        // 获取已执行的迁移
        $executed = [];
        $stmt = $this->pdo->query('SELECT migration_name FROM schema_migrations');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $executed[$row['migration_name']] = true;
        }

        // 过滤出未执行的迁移
        $pending = [];
        foreach ($allFiles as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            
            // 跳过第一个迁移（它只创建 schema_migrations 表，已在 ensureMigrationsTable 处理）
            if ($name === '001_create_schema_migrations') {
                continue;
            }
            
            if (!isset($executed[$name])) {
                $pending[$file] = $name;
            }
        }

        // 按文件名排序（确保按顺序执行）
        ksort($pending);
        return $pending;
    }

    /**
     * 执行单个迁移
     */
    private function executeMigration(string $file, string $name): void {
        $migration = require $file;

        // 在事务中执行
        $this->pdo->beginTransaction();

        try {
            $migration->up($this->pdo);

            // 记录到 schema_migrations
            $stmt = $this->pdo->prepare(
                'INSERT OR IGNORE INTO schema_migrations (migration_name) VALUES (:name)'
            );
            $stmt->execute(['name' => $name]);

            $this->pdo->commit();
        } catch (Exception $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * 获取最后执行的迁移名
     */
    private function getLastExecutedMigration(): ?string {
        $stmt = $this->pdo->query(
            'SELECT migration_name FROM schema_migrations ORDER BY id DESC LIMIT 1'
        );
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['migration_name'] : null;
    }
}

// ============================================
// 主流程
// ============================================

// 确定数据库路径
$dbPath = isset($options['database'])
    ? $options['database']
    : AppConfig::path('DB_PATH', APP_PRIVATE_ROOT . '/data/marx_nexus.db');

echo "🔧 思想星空 - 数据库迁移工具\n";
echo "📂 数据库: {$dbPath}\n\n";

try {
    $runner = new MigrationRunner($dbPath);

    if (isset($options['status'])) {
        $runner->status();
    } elseif (isset($options['rollback'])) {
        $runner->rollback();
    } else {
        $runner->run();
    }

} catch (RuntimeException $e) {
    echo "\n❌ 错误: " . $e->getMessage() . "\n";
    exit(1);
}
