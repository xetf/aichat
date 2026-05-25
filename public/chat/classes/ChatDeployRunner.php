<?php

/**
 * @file ChatDeployRunner.php
 * @brief 后台「一键部署」业务逻辑：git pull + composer install + opcache reset
 *
 * 设计思路：
 *  - 容器化部署常见痛点：PHP 容器内的 PHP 不能 docker restart 自己（鸡生蛋）。
 *  - 解决：用 opcache_reset() 替代「重启 PHP-FPM」——下次请求会重新加载字节码，
 *    等效于 OPcache 被清空。
 *  - composer / git 都用 exec 调用，需要容器内有这两个命令。
 */
class ChatDeployRunner {

    /** @var string 项目根目录（含 composer.json 的目录） */
    private string $appRoot;

    /** @var int 每个命令的最大执行时间（秒），防止 web 请求被 fastcgi 提前 kill */
    private int $perStepTimeoutSec;

    public function __construct(?string $appRoot = null, int $perStepTimeoutSec = 180) {
        if ($appRoot === null) {
            if (!class_exists('AppConfig')) {
                require_once API_DIR . '/classes/AppConfig.php';
            }
            $appRoot = AppConfig::appRoot();
        }
        $this->appRoot = rtrim($appRoot, "/\\");
        $this->perStepTimeoutSec = max(30, $perStepTimeoutSec);
    }

    public function status(): array {
        $env = $this->readDeployEnv();
        return [
            'app_root' => $this->appRoot,
            'script_path' => $this->scriptPath(),
            'script_exists' => is_file($this->scriptPath()),
            'env_path' => $this->envPath(),
            'env_exists' => is_file($this->envPath()),
            'php_container' => (string)($env['PHP_CONTAINER'] ?? 'xzmustudy'),
            'project_path_in_container' => (string)($env['PROJECT_PATH_IN_CONTAINER'] ?? '/www/sites/test/index'),
            'composer_mirror' => (string)($env['COMPOSER_MIRROR'] ?? 'https://mirrors.aliyun.com/composer/'),
            'composer_json_exists' => is_file($this->appRoot . '/composer.json'),
            'composer_lock_exists' => is_file($this->appRoot . '/composer.lock'),
            'vendor_exists' => is_dir($this->appRoot . '/vendor'),
            'git_dir_exists' => is_dir($this->appRoot . '/.git'),
            'git_available' => $this->commandExists('git'),
            'composer_available' => $this->commandExists('composer'),
            'bash_available' => $this->commandExists('bash'),
            'docker_available' => $this->commandExists('docker'),
            'exec_available' => $this->execAvailable(),
            'opcache_enabled' => function_exists('opcache_get_status') && @opcache_get_status(false) !== false,
            'php_version' => PHP_VERSION,
            'now' => date('Y-m-d H:i:s'),
        ];
    }

    private function envPath(): string {
        return $this->appRoot . '/deploy/.deploy.env';
    }

    private function scriptPath(): string {
        return $this->appRoot . '/deploy/1panel-deploy.sh';
    }

    private function readDeployEnv(): array {
        $path = $this->envPath();
        if (!is_file($path)) {
            return [];
        }
        $vars = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim(str_replace("\r", '', $line));
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $vars[trim($key)] = trim($value);
        }
        return $vars;
    }

    private function execAvailable(): bool {
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        return function_exists('exec') && !in_array('exec', $disabled, true);
    }

    /**
     * 检查某个命令是否在 PATH 中可用
     */
    private function commandExists(string $cmd): bool {
        if (!$this->execAvailable()) {
            return false;
        }
        // 防御性：只允许小写字母 / 数字 / 短横线
        if (!preg_match('/^[a-z0-9_\\-]+$/i', $cmd)) {
            return false;
        }
        $output = [];
        $code = 1;
        // Linux 用 command -v，更便携；Windows 不在目标范围
        @exec('command -v ' . escapeshellarg($cmd) . ' 2>/dev/null', $output, $code);
        return $code === 0 && !empty($output);
    }

    /**
     * 在项目根目录执行命令，返回 exit_code / output / duration
     */
    private function runCommand(string $cmd, string $label): array {
        if (!$this->execAvailable()) {
            return $this->failedStep($label, $cmd, 'PHP exec() 不可用，可能被 disable_functions 禁用');
        }
        @set_time_limit($this->perStepTimeoutSec + 30);
        $start = microtime(true);

        // 切到项目根，合并 stderr 到 stdout
        // 用 timeout 命令限制最大时长（如果可用），避免一直挂着
        $hasTimeout = $this->commandExists('timeout');
        $fullCmd = 'cd ' . escapeshellarg($this->appRoot) . ' && ';
        if ($hasTimeout && !str_starts_with($cmd, 'nohup ')) {
            $fullCmd .= 'timeout ' . (int)$this->perStepTimeoutSec . ' sh -c ' . escapeshellarg($cmd);
        } else {
            $fullCmd .= $cmd;
        }
        $fullCmd .= ' 2>&1';

        $output = [];
        $code = 0;
        exec($fullCmd, $output, $code);

        $duration = (int)round((microtime(true) - $start) * 1000);
        return [
            'label' => $label,
            'command' => $cmd,
            'exit_code' => $code,
            'duration_ms' => $duration,
            'success' => $code === 0,
            'output' => implode("\n", $output),
        ];
    }

    /**
     * 执行 git pull
     */
    public function gitPull(): array {
        if (!is_dir($this->appRoot . '/.git')) {
            return [
                'label' => 'git pull',
                'success' => false,
                'exit_code' => -1,
                'duration_ms' => 0,
                'command' => 'git pull',
                'output' => '项目根目录不是一个 git 仓库（.git 目录不存在）',
            ];
        }
        if (!$this->commandExists('git')) {
            return [
                'label' => 'git pull',
                'success' => false,
                'exit_code' => -1,
                'duration_ms' => 0,
                'command' => 'git pull',
                'output' => '容器内未安装 git 命令。请在宿主机 git pull，或在 PHP 容器内安装 git。',
            ];
        }
        // 关键：HOME 没设的话 git 可能找不到 ~/.gitconfig
        $env = 'HOME=' . escapeshellarg(sys_get_temp_dir()) . ' ';
        return $this->runCommand($env . 'git pull --ff-only', 'git pull');
    }

    /**
     * 执行 composer install
     */
    public function composerInstall(): array {
        if (!is_file($this->appRoot . '/composer.json')) {
            return [
                'label' => 'composer install',
                'success' => false,
                'exit_code' => -1,
                'duration_ms' => 0,
                'command' => 'composer install',
                'output' => '项目根目录缺少 composer.json',
            ];
        }
        if (!$this->commandExists('composer')) {
            return [
                'label' => 'composer install',
                'success' => false,
                'exit_code' => -1,
                'duration_ms' => 0,
                'command' => 'composer install',
                'output' => '容器内未安装 composer 命令。请用宿主机的 deploy/1panel-deploy.sh 安装一次。',
            ];
        }
        // composer 需要 HOME 写 ~/.composer 缓存
        $env = 'HOME=' . escapeshellarg(sys_get_temp_dir())
            . ' COMPOSER_HOME=' . escapeshellarg(sys_get_temp_dir() . '/composer')
            . ' COMPOSER_ALLOW_SUPERUSER=1 ';
        return $this->runCommand(
            $env . 'composer install --no-dev --optimize-autoloader --prefer-dist --no-interaction --no-progress',
            'composer install'
        );
    }

    /**
     * 重置 OPcache（等效"重启 PHP-FPM"的核心目的）
     */
    public function opcacheReset(): array {
        $start = microtime(true);
        $success = false;
        $message = '';
        if (!function_exists('opcache_reset')) {
            $message = 'opcache_reset 函数不存在：当前 PHP 未启用 OPcache 扩展，无需操作';
            $success = true; // 没开 OPcache 也算 OK
        } else {
            $ok = @opcache_reset();
            if ($ok === true) {
                $success = true;
                $message = 'OPcache 已重置：下次请求会重新加载所有 PHP 文件字节码';
            } else {
                $success = false;
                $message = 'opcache_reset 调用返回 false：OPcache 可能被 opcache.restrict_api 限制了访问';
            }
        }
        $duration = (int)round((microtime(true) - $start) * 1000);
        return [
            'label' => 'opcache reset',
            'command' => 'opcache_reset()',
            'exit_code' => $success ? 0 : 1,
            'duration_ms' => $duration,
            'success' => $success,
            'output' => $message,
        ];
    }

    public function runAll(string $container = 'xzmustudy', string $projectPath = '/www/sites/test/index', string $composerMirror = 'https://mirrors.aliyun.com/composer/'): array {
        $container = trim($container);
        $projectPath = rtrim(trim($projectPath), '/');
        $composerMirror = trim($composerMirror) !== '' ? trim($composerMirror) : 'https://mirrors.aliyun.com/composer/';
        $this->validateContainer($container);
        $this->validateProjectPath($projectPath);

        $steps = [];
        $steps[] = $this->writeDeployEnv($container, $projectPath, $composerMirror);
        $steps[] = $this->runDeployScript();
        $steps[] = $this->runClassLoadCheck($container, $projectPath);
        $steps[] = $this->runOfficeSmoke($container, $projectPath);
        $steps[] = $this->scheduleRestart($container);
        $allOk = true;
        foreach ($steps as $s) {
            if (empty($s['success'])) {
                $allOk = false;
                break;
            }
        }
        return [
            'success' => $allOk,
            'steps' => $steps,
        ];
    }

    private function validateContainer(string $container): void {
        if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $container)) {
            throw new InvalidArgumentException('容器名格式不正确');
        }
    }

    private function validateProjectPath(string $projectPath): void {
        if (!preg_match('#^/[A-Za-z0-9._/\-]+$#', $projectPath)) {
            throw new InvalidArgumentException('容器内项目路径格式不正确');
        }
    }

    private function writeDeployEnv(string $container, string $projectPath, string $composerMirror): array {
        $start = microtime(true);
        $content = "PHP_CONTAINER={$container}\nPROJECT_PATH_IN_CONTAINER={$projectPath}\nCOMPOSER_MIRROR={$composerMirror}\n";
        $existingEnv = $this->readDeployEnv();
        $existingMatches = $this->deployEnvMatches($existingEnv, $container, $projectPath, $composerMirror);
        if ($existingMatches) {
            return [
                'label' => '确认 deploy/.deploy.env',
                'command' => 'read deploy/.deploy.env',
                'exit_code' => 0,
                'duration_ms' => (int)round((microtime(true) - $start) * 1000),
                'success' => true,
                'output' => "deploy/.deploy.env 已存在且配置一致，继续执行。\n" . $content,
            ];
        }
        $dir = dirname($this->envPath());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $ok = is_dir($dir) && @file_put_contents($this->envPath(), $content, LOCK_EX) !== false;
        if (!$ok && $existingMatches) {
            $ok = true;
        }
        return [
            'label' => '写入 deploy/.deploy.env',
            'command' => 'write deploy/.deploy.env',
            'exit_code' => $ok ? 0 : 1,
            'duration_ms' => (int)round((microtime(true) - $start) * 1000),
            'success' => $ok,
            'output' => $ok ? $content : '写入 deploy/.deploy.env 失败，且现有配置与页面填写不一致。请检查 deploy 目录或 .deploy.env 文件权限。',
        ];
    }

    private function runDeployScript(): array {
        if (!is_file($this->scriptPath())) {
            return $this->failedStep('执行 deploy/1panel-deploy.sh', 'bash deploy/1panel-deploy.sh', '脚本不存在：' . $this->scriptPath());
        }
        if (!$this->commandExists('bash')) {
            return $this->failedStep('执行 deploy/1panel-deploy.sh', 'bash deploy/1panel-deploy.sh', '当前运行环境找不到 bash 命令');
        }
        if (!$this->commandExists('docker')) {
            return $this->skippedStep('跳过 deploy/1panel-deploy.sh', 'bash deploy/1panel-deploy.sh', "当前后台 PHP 进程找不到 docker，说明它不在 1Panel 宿主机环境中。\n该脚本必须在能执行 docker 的宿主机上运行；本次后台部署将跳过宿主机脚本，后续使用 OPcache reset 兜底让新 PHP 代码生效。");
        }
        return $this->runCommand('DEPLOY_SKIP_RESTART=1 bash deploy/1panel-deploy.sh', '执行 deploy/1panel-deploy.sh（跳过脚本内重启）');
    }

    private function runClassLoadCheck(string $container, string $projectPath): array {
        if (!$this->commandExists('docker')) {
            return $this->skippedStep('跳过三件套类加载检测', 'docker exec ' . $container . ' php -r ...', '当前后台 PHP 进程找不到 docker，无法从后台进入 PHP 容器执行类加载检测。');
        }
        $autoload = $projectPath . '/vendor/autoload.php';
        $php = 'require ' . var_export($autoload, true) . ';'
            . 'echo "PhpWord " . (class_exists("PhpOffice\\\\PhpWord\\\\PhpWord") ? "OK" : "FAIL") . PHP_EOL;'
            . 'echo "PhpSpreadsheet " . (class_exists("PhpOffice\\\\PhpSpreadsheet\\\\Spreadsheet") ? "OK" : "FAIL") . PHP_EOL;'
            . 'echo "PhpPresentation " . (class_exists("PhpOffice\\\\PhpPresentation\\\\PhpPresentation") ? "OK" : "FAIL") . PHP_EOL;';
        $cmd = 'docker exec ' . escapeshellarg($container) . ' php -r ' . escapeshellarg($php);
        return $this->runCommand($cmd, '三件套类加载检测');
    }

    private function runOfficeSmoke(string $container, string $projectPath): array {
        if (!$this->commandExists('docker')) {
            return $this->skippedStep('跳过端到端 Office 管道检测', 'docker exec -w ' . $projectPath . ' ' . $container . ' php scripts/smoke_office_pipeline.php', '当前后台 PHP 进程找不到 docker，无法从后台进入 PHP 容器执行 smoke 脚本。');
        }
        $cmd = 'docker exec -w ' . escapeshellarg($projectPath) . ' ' . escapeshellarg($container) . ' php scripts/smoke_office_pipeline.php';
        return $this->runCommand($cmd, '端到端 Office 管道检测');
    }

    private function scheduleRestart(string $container): array {
        if (!$this->commandExists('docker')) {
            $step = $this->opcacheReset();
            $step['label'] = 'OPcache reset 兜底（无法 docker restart）';
            $step['output'] .= "\n\n当前后台 PHP 进程找不到 docker，无法执行 docker restart {$container}。\n如果后续仍遇到旧代码缓存，请在 1Panel 面板或 SSH 宿主机手动重启 PHP 容器。";
            return $step;
        }
        $logDir = $this->appRoot . '/private/data/chat-deploy';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $logPath = $logDir . '/restart-' . date('Ymd-His') . '.log';
        $inner = 'sleep 1; docker restart ' . escapeshellarg($container)
            . '; sleep 2; docker ps --format ' . escapeshellarg('{{.Names}}\t{{.Status}}')
            . ' | grep -F -- ' . escapeshellarg($container);
        $cmd = 'nohup sh -c ' . escapeshellarg($inner) . ' > ' . escapeshellarg($logPath) . ' 2>&1 < /dev/null & echo scheduled';
        $step = $this->runCommand($cmd, '调度重启 PHP 容器');
        if ($step['success']) {
            $step['output'] = "已在后台执行：\n" . $inner . "\n\n重启日志：{$logPath}\n页面可能会短暂断开，刷新后再验证 Word 生成功能。";
        }
        return $step;
    }

    private function deployEnvMatches(array $env, string $container, string $projectPath, string $composerMirror): bool {
        $envContainer = trim((string)($env['PHP_CONTAINER'] ?? ''));
        $envProjectPath = rtrim(trim((string)($env['PROJECT_PATH_IN_CONTAINER'] ?? '')), '/');
        $envComposerMirror = trim((string)($env['COMPOSER_MIRROR'] ?? ''));
        if ($envContainer !== $container || $envProjectPath !== $projectPath) {
            return false;
        }
        return $envComposerMirror === '' || $envComposerMirror === $composerMirror;
    }

    private function failedStep(string $label, string $command, string $output): array {
        return [
            'label' => $label,
            'command' => $command,
            'exit_code' => 1,
            'duration_ms' => 0,
            'success' => false,
            'output' => $output,
        ];
    }

    private function skippedStep(string $label, string $command, string $output): array {
        return [
            'label' => $label,
            'command' => $command,
            'exit_code' => 0,
            'duration_ms' => 0,
            'success' => true,
            'skipped' => true,
            'output' => $output,
        ];
    }
}
