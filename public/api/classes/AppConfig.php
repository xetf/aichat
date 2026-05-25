<?php
/**
 * @file AppConfig.php
 * @brief 应用配置管理器 - 统一读取环境变量和配置项
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 配置来源优先级：
 * 1. 系统环境变量（最高优先级）
 * 2. 项目根目录 .env 文件
 * 3. 安全默认值（最低优先级）
 */

class AppConfig
{
    /** @var array|null 已加载的环境变量缓存 */
    private static ?array $envCache = null;

    /** @var string .env 文件路径 */
    private static string $envPath;

    /** @var string 应用根目录，安全部署时通常是 public 的上一级 */
    private static string $appRoot;

    /**
     * 初始化配置（必须在首次使用前调用）
     *
     * @param string $projectRoot 项目根目录路径
     */
    public static function init(string $projectRoot): void
    {
        self::$appRoot = self::normalizePath($projectRoot);
        self::$envPath = self::$appRoot . DIRECTORY_SEPARATOR . '.env';
        self::loadEnvFile();
    }

    /**
     * 根据代码根目录识别应用根目录。
     *
     * 兼容两种部署形态：
     * - 本地开发：项目根目录直接包含 api/admin/css/js
     * - 安全部署：Web root 指向 public，.env/private 位于 public 的上一级
     */
    public static function detectAppRoot(string $codeRoot): string
    {
        $codeRoot = self::normalizePath($codeRoot);
        $baseName = basename($codeRoot);

        if (in_array($baseName, ['public', 'index'], true)) {
            return dirname($codeRoot);
        }

        return $codeRoot;
    }

    /**
     * 获取应用根目录。
     */
    public static function appRoot(): string
    {
        return self::$appRoot ?? self::normalizePath(dirname(__DIR__, 2));
    }

    /**
     * 获取路径配置。相对路径会自动基于应用根目录解析。
     */
    public static function path(string $key, string $default = ''): string
    {
        $value = self::get($key, $default);
        return self::resolvePath($value, self::appRoot());
    }

    /**
     * 解析路径，支持 {APP_ROOT} / {PRIVATE_ROOT} 占位符和相对路径。
     */
    public static function resolvePath(string $path, ?string $baseRoot = null): string
    {
        $baseRoot = $baseRoot ? self::normalizePath($baseRoot) : self::appRoot();
        $path = trim($path);

        if ($path === '') {
            return $baseRoot;
        }

        $privateRootValue = self::get('PRIVATE_ROOT', '');
        $privateRoot = ($privateRootValue !== '' && $privateRootValue !== $path)
            ? self::resolvePath($privateRootValue, $baseRoot)
            : $baseRoot . DIRECTORY_SEPARATOR . 'private';

        $path = str_replace(
            ['{APP_ROOT}', '{PRIVATE_ROOT}'],
            [$baseRoot, $privateRoot],
            $path
        );
        $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);

        if (self::isAbsolutePath($path)) {
            return self::normalizePath($path);
        }

        return self::normalizePath($baseRoot . DIRECTORY_SEPARATOR . $path);
    }

    /**
     * 获取字符串类型配置项
     *
     * @param string $key   配置键名（如 'OPENROUTER_API_KEY'）
     * @param string $default 默认值（当配置不存在时返回）
     * @return string 配置值
     */
    public static function get(string $key, string $default = ''): string
    {
        // 优先检查系统环境变量
        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        // 其次检查 .env 文件
        if (self::$envCache !== null && isset(self::$envCache[$key])) {
            return self::$envCache[$key];
        }

        // 返回默认值
        return $default;
    }

    /**
     * 获取布尔类型配置项
     *
     * 支持 true/false、yes/no、1/0 等常见写法
     *
     * @param string      $key     配置键名
     * @param bool        $default 默认值
     * @return bool 解析后的布尔值
     */
    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key, '');

        if ($value === '') {
            return $default;
        }

        // 常见真值
        return in_array(strtolower(trim($value)), ['true', 'yes', '1', 'on'], true);
    }

    /**
     * 获取整数类型配置项
     *
     * @param string $key     配置键名
     * @param int    $default 默认值
     * @return int 解析后的整数值
     */
    public static function int(string $key, int $default = 0): int
    {
        $value = self::get($key, '');

        if ($value === '' || !is_numeric($value)) {
            return $default;
        }

        return (int) $value;
    }

    /**
     * 判断当前是否为调试模式
     *
     * @return bool 是否开启调试
     */
    public static function isDebug(): bool
    {
        return self::bool('APP_DEBUG', false);
    }

    /**
     * 判断当前运行环境
     *
     * @return string 环境标识 (development|testing|production)
     */
    public static function env(): string
    {
        return self::get('APP_ENV', 'production');
    }

    /**
     * 判断是否为生产环境
     *
     * @return bool 是否生产环境
     */
    public static function isProduction(): bool
    {
        return self::env() === 'production';
    }

    /**
     * 加载 .env 文件到内存缓存
     *
     * 解析规则：
     * - 忽略以 # 开头的注释行
     * - 忽略空行
     * - 支持 KEY=VALUE 格式
     * - VALUE 两端的空格和引号会被去除
     *
     * @return void
     */
    private static function loadEnvFile(): void
    {
        self::$envCache = [];

        if (!file_exists(self::$envPath)) {
            return;
        }

        $lines = file(self::$envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        foreach ($lines as $line) {
            $line = trim($line);

            // 跳过注释行和空行
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            // 解析 KEY=VALUE
        $equalsPos = strpos($line, '=');
        if ($equalsPos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $equalsPos));
            $value = trim(substr($line, $equalsPos + 1));

            // 去除值两端的引号
            $value = self::stripQuotes($value);

            self::$envCache[$key] = $value;
        }
    }

    /**
     * 去除字符串两端的双引号或单引号
     *
     * @param string $value 原始值
     * @return string 去除引号后的值
     */
    private static function stripQuotes(string $value): string
    {
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) ||
            (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            return substr($value, 1, -1);
        }

        return $value;
    }

    private static function normalizePath(string $path): string
    {
        $realPath = realpath($path);
        if ($realPath !== false) {
            return rtrim($realPath, DIRECTORY_SEPARATOR);
        }

        return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $path) === 1;
    }
}
