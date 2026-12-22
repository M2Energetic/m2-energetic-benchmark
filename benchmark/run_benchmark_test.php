#!/usr/bin/env php
<?php

declare(strict_types=1);

$moduleRoot = dirname(__DIR__, 1);
$runner = __DIR__ . '/run_benchmark.php';
$fixture = sys_get_temp_dir() . '/m2energetic-benchmark-test-' . getmypid();
$root = $fixture . '/shop';
$bin = $fixture . '/bin';
$log = $fixture . '/commands.log';
$runnerToInterrupt = null;
$fixtureToInterrupt = null;
$processToInterrupt = null;
$schedulerProcessesToStop = [];

function assertBenchmark(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function prepareBenchmarkFixture(
    string $fixture,
    string $bin,
    string $log,
    bool $initialModuleEnabled = true,
    ?string $guestTargets = null,
    bool $collectorModuleExists = true
): string
{
    $root = $fixture . '/shop';
    foreach ([
        $root . '/app/etc',
        $root . '/var/energetic/samples/catalog_product_view',
        $root . '/var/energetic/benchmark',
        $root . '/var/energetic/scheduler',
        $root . '/bin',
        $root . '/vendor/energetic/m2-energetic/bin',
        $bin,
    ] as $directory) {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create smoke fixture.');
        }
    }

    file_put_contents(
        $root . '/app/etc/env.php',
        "<?php\n// original bytes\nreturn ['crypt' => ['key' => 'fixture'], 'energetic' => ['enabled' => 1, 'keep' => 'value', 'debug' => ['wait_after_trigger' => 1]]];\n"
    );
    file_put_contents(
        $root . '/var/energetic/scheduler/test-port',
        (string) allocateBenchmarkSchedulerPort()
    );
    $schedulerPort = readBenchmarkSchedulerPort($root);
    file_put_contents(
        $root . '/var/energetic/scheduler/config.toml',
        'tcp_listen_addr = "127.0.0.1:' . $schedulerPort . '"' . PHP_EOL
    );
    file_put_contents($root . '/app/etc/config.php', "<?php return ['modules' => ['Energetic_M2Energetic' => 1, 'Energetic_M2EnergeticCollector' => 1]];\n");
    file_put_contents(
        $root . '/var/energetic/samples/catalog_product_view/samples.txt',
        "guest: yes\ncustomer: no\ncold_requests: yes\nhot_requests: yes\n"
    );
    file_put_contents(
        $root . '/var/energetic/benchmark/metadata.txt',
        "guest: no\ncustomer: no\ncold_requests: no\nhot_requests: no\n"
    );
    file_put_contents(
        $root . '/var/energetic/benchmark/targets_guest.txt',
        $guestTargets ?? "GET https://energetic_cz.shop.example.test/a\n\nGET https://energetic_de.shop.example.test/b\nX-Benchmark-Fixture: preserved\n"
    );
    file_put_contents(
        $root . '/app/etc/config.php.state',
        'ENERGETIC_M2ENERGETIC_ENABLED=' . ($initialModuleEnabled ? '1' : '0') . PHP_EOL
        . 'ENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=' . ($initialModuleEnabled ? '1' : '0') . PHP_EOL
    );
    if ($collectorModuleExists) {
        file_put_contents($root . '/app/etc/collector-module-exists', '1');
    }
    $magento = <<<'PHP'
#!/usr/bin/env php
<?php
$arguments = array_slice($argv, 1);
$command = $arguments[0] ?? '';
$module = $arguments[1] ?? '';
file_put_contents(
    getenv('BENCHMARK_LOG'),
    'magento ' . implode(' ', $arguments) . PHP_EOL,
    FILE_APPEND
);
$cronLock = @fopen(getenv('MAGE_ROOT') . '/var/energetic/scheduler/cron.lock', 'c');
if (false === $cronLock || flock($cronLock, LOCK_EX | LOCK_NB)) {
    if (is_resource($cronLock)) {
        flock($cronLock, LOCK_UN);
        fclose($cronLock);
    }
    fwrite(STDERR, "Benchmark did not hold the Energetic scheduler cron lock.\n");
    exit(21);
}
fclose($cronLock);
file_put_contents(getenv('BENCHMARK_LOG'), "cron-lock-held=yes\n", FILE_APPEND);
$statePath = getenv('MAGE_ROOT') . '/app/etc/config.php.state';
if ($command === 'module:status') {
    if ($module === 'Energetic_M2EnergeticCollector' && !is_file(getenv('MAGE_ROOT') . '/app/etc/collector-module-exists')) {
        echo "Energetic_M2EnergeticCollector : Module does not exist\n";
        exit(0);
    }
    $state = file_get_contents($statePath);
    $stateKey = strtoupper($module) . '_ENABLED=';
    preg_match('/^' . preg_quote($stateKey, '/') . '([01])$/m', $state, $matches);
    echo ($matches[1] ?? '0') === '1'
        ? $module . " : Module is enabled\n"
        : $module . " : Module is disabled\n";
} elseif ($command === 'module:disable' || $command === 'module:enable') {
    if ($module === 'Energetic_M2EnergeticCollector' && !is_file(getenv('MAGE_ROOT') . '/app/etc/collector-module-exists')) {
        echo "Unknown module(s): 'Energetic_M2EnergeticCollector'\n";
        exit(1);
    }
    if ($command === 'module:disable' && $module === 'Energetic_M2Energetic' && getenv('FAIL_MODULE_DISABLE') === '1') {
        fwrite(STDERR, "Injected module:disable failure detail\n");
        exit(2);
    }
    $state = file_get_contents($statePath);
    $stateKey = strtoupper($module) . '_ENABLED=';
    preg_match('/^' . preg_quote($stateKey, '/') . '([01])$/m', $state, $matches);
    $current = ($matches[1] ?? '0') === '1';
    $requested = $command === 'module:enable';
    if ($current === $requested) {
        echo "No modules were changed.\n";
        exit(1);
    }
    $state = preg_replace(
        '/^' . preg_quote($stateKey, '/') . '[01]$/m',
        $stateKey . ($requested ? '1' : '0'),
        $state
    );
    file_put_contents($statePath, $state);
} elseif ($command === 'setup:di:compile' && getenv('BLOCK_DI_COMPILE') === '1') {
    file_put_contents(getenv('MAGE_ROOT') . '/app/etc/di-compile-started', '1');
    while (!is_file(getenv('MAGE_ROOT') . '/app/etc/di-compile-continue')) {
        usleep(10000);
    }
} elseif ($command === 'setup:di:compile' && getenv('BLOCK_BENCHMARK') === '1') {
    file_put_contents(getenv('MAGE_ROOT') . '/app/etc/benchmark-started', '1');
    while (!is_file(getenv('MAGE_ROOT') . '/app/etc/benchmark-continue')) {
        usleep(10000);
    }
} elseif ($command === 'setup:di:compile' && getenv('FAIL_DI_COMPILE_RMDIR_ONCE') === '1') {
    $failureMarker = getenv('MAGE_ROOT') . '/app/etc/di-compile-rmdir-failed-once';
    if (getenv('FAIL_DI_COMPILE_RMDIR_ALWAYS') === '1'
        || !is_file($failureMarker)
    ) {
        file_put_contents($failureMarker, '1');
        fwrite(STDERR, "The directory cannot be deleted Warning!rmdir(/var/www/html/generated/code): Directory not empty\n");
        exit(1);
    }
} elseif ($command === 'setup:di:compile' && getenv('FAIL_DI_COMPILE_ONCE') === '1') {
    $failureMarker = getenv('MAGE_ROOT') . '/app/etc/di-compile-failed-once';
    if (!is_file($failureMarker)) {
        file_put_contents($failureMarker, '1');
        fwrite(STDOUT, "Injected setup:di:compile stdout detail\n");
        fwrite(STDERR, "Injected setup:di:compile stderr detail\n");
        exit(3);
    }
}
PHP;
    file_put_contents($root . '/bin/magento', $magento);

    chmod($root . '/bin/magento', 0700);
    file_put_contents($log, '');

    $schedulerWorker = <<<'PHP'
<?php
$root = getenv('MAGE_ROOT');
$directory = $root . '/var/energetic/scheduler';
$lock = fopen($directory . '/process.lock', 'c');
if (false === $lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(1);
$server = @stream_socket_server('tcp://127.0.0.1:' . getenv('BENCHMARK_SCHEDULER_PORT'));
if (false === $server) exit(2);
file_put_contents($directory . '/process.pid', getmypid() . PHP_EOL, LOCK_EX);
file_put_contents(getenv('BENCHMARK_LOG'), "scheduler-started\n", FILE_APPEND);
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static function () use ($server, $directory) {
    @unlink($directory . '/process.pid');
    file_put_contents(getenv('BENCHMARK_LOG'), "scheduler-stopped\n", FILE_APPEND);
    fclose($server);
    exit(0);
});
while (true) {
    $connection = @stream_socket_accept($server, 0.1);
    if (is_resource($connection)) fclose($connection);
}
PHP;
    file_put_contents(
        $root . '/vendor/energetic/m2-energetic/bin/m2energetic-scheduler-worker.php',
        $schedulerWorker
    );
    $schedulerWrapper = <<<'PHP'
#!/usr/bin/env php
<?php
$root = getenv('MAGE_ROOT');
$worker = $root . '/vendor/energetic/m2-energetic/bin/m2energetic-scheduler-worker.php';
$command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($worker) . ' >/dev/null 2>&1 &';
exec($command);
usleep(20000);
PHP;
    file_put_contents(
        $root . '/vendor/energetic/m2-energetic/bin/m2energetic-scheduler',
        $schedulerWrapper
    );
    chmod($root . '/vendor/energetic/m2-energetic/bin/m2energetic-scheduler', 0700);

    $bootstrap = <<<'PHP'
<?php
namespace Symfony\Component\Console\Output {
    class ConsoleOutput {}
}
namespace Symfony\Component\Console\Helper {
    class ProgressBar
    {
        private $current = 0;
        private $maximum = 0;
        public function __construct($output) {}
        public function setFormat($format) {}
        public function start($maximum) { $this->maximum = $maximum; }
        public function advance() { $this->current++; }
        public function finish() { fwrite(STDERR, sprintf("PROGRESS %d/%d\n", $this->current, $this->maximum)); }
        public function clear() {}
        public function display() {}
    }
}
namespace Magento\Framework\App {
    class Bootstrap
    {
        public static function create($basePath, $server) { return new self(); }
        public function getObjectManager() { return new \BenchmarkObjectManager(); }
    }
    class State { public function setAreaCode($area) {} }
    class DeploymentConfig
    {
        public function get($key, $defaultValue = null)
        {
            if ($key === 'energetic/trigger/host') return '127.0.0.1';
            if ($key === 'energetic/tcp/port') return (int) getenv('BENCHMARK_SCHEDULER_PORT');
            if ($key === 'energetic/debug/wait_after_trigger') return getenv('BENCHMARK_WAIT_AFTER_TRIGGER') === '1' ? 1 : $defaultValue;
            return $defaultValue;
        }
    }
}
namespace Magento\Framework\Exception {
    class LocalizedException extends \Exception {}
}
namespace Magento\Framework {
    class UrlInterface { public const URL_TYPE_LINK = 'link'; }
}
namespace Magento\Store\Model {
    class StoreManagerInterface
    {
        public function getStores()
        {
            $class = 'BenchmarkStore';
            return [
                new $class('admin', 0),
                new $class('default', 1),
                new $class('energetic_cz', 1900),
                new $class('energetic_de', 1901),
            ];
        }
    }
}
namespace {
    define('BP', dirname(__DIR__));
    class BenchmarkObjectManager
    {
        public function get($type)
        {
            if ($type === \Magento\Framework\App\State::class) return new \Magento\Framework\App\State();
            if (substr($type, -16) === 'DeploymentConfig') return new $type();
            if ($type === \Magento\Store\Model\StoreManagerInterface::class) return new \Magento\Store\Model\StoreManagerInterface();
            throw new \RuntimeException('Unexpected dependency: ' . $type);
        }
    }
    class BenchmarkStore
    {
        private $code;
        private $id;
        public function __construct($code, $id) { $this->code = $code; $this->id = $id; }
        public function getId() { return $this->id; }
        public function getCode() { return $this->code; }
        public function isUrlSecure() { return true; }
        public function getBaseUrl($type, $secure) { return 'https://' . $this->code . '.shop.example.test/'; }
    }
}
PHP;
    file_put_contents($root . '/app/bootstrap.php', $bootstrap);

    $curl = <<<'SH'
#!/bin/sh
printf 'curl %s\n' "$*" >> "$BENCHMARK_LOG"
exit 0
SH;
    file_put_contents($bin . '/curl', $curl);
    chmod($bin . '/curl', 0700);
    $vegeta = <<<'PHP'
#!/usr/bin/env __PHP_BINARY__
<?php
$args = array_slice($argv, 1);
$command = array_shift($args);
if (in_array('-help', $args, true)) exit(0);
file_put_contents(getenv('BENCHMARK_LOG'), 'vegeta ' . implode(' ', array_merge([$command], $args)) . PHP_EOL, FILE_APPEND);
$options = [];
$targetPath = null;
foreach ($args as $arg) {
    if (strpos($arg, '-') === 0 && strpos($arg, '=') !== false) {
        [$key, $value] = explode('=', $arg, 2);
        $options[$key] = $value;
    } elseif (is_file($arg)) {
        $targetPath = $arg;
    }
}
if ($command === 'attack') {
    $cronLock = fopen(getenv('MAGE_ROOT') . '/var/energetic/scheduler/cron.lock', 'c');
    $cronLockAcquired = flock($cronLock, LOCK_EX | LOCK_NB);
    if ($cronLockAcquired) {
        flock($cronLock, LOCK_UN);
        fclose($cronLock);
        exit(24);
    }
    fclose($cronLock);
    file_put_contents(getenv('BENCHMARK_LOG'), "cron-lock-held-during-attack=yes\n", FILE_APPEND);
    if (getenv('BLOCK_BENCHMARK') === '1') {
        file_put_contents(getenv('MAGE_ROOT') . '/app/etc/benchmark-started', '1');
        while (!is_file(getenv('MAGE_ROOT') . '/app/etc/benchmark-continue')) {
            usleep(10000);
        }
    }
    if (getenv('FAIL_ATTACK') === '1' && strpos($options['-name'] ?? '', 'cold-disabled') === 0) exit(17);
    if (!isset($options['-name'], $options['-targets'], $options['-output'], $options['-duration'])) exit(18);
    $schedulerEnabled = strpos($options['-name'], 'enabled') !== false;
    $schedulerLock = fopen(getenv('MAGE_ROOT') . '/var/energetic/scheduler/process.lock', 'c');
    $lockAcquired = flock($schedulerLock, LOCK_EX | LOCK_NB);
    if ($schedulerEnabled) {
        $pidFile = getenv('MAGE_ROOT') . '/var/energetic/scheduler/process.pid';
        $port = (int) getenv('BENCHMARK_SCHEDULER_PORT');
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage, 1);
        if ($lockAcquired || !is_file($pidFile) || false === $socket) exit(22);
        fclose($socket);
    } elseif (!$lockAcquired || is_file(getenv('MAGE_ROOT') . '/var/energetic/scheduler/process.pid')) {
        exit(23);
    }
    if ($lockAcquired) flock($schedulerLock, LOCK_UN);
    fclose($schedulerLock);
    preg_match_all('~^(GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\s+(https?://\S+)~m', file_get_contents($options['-targets']), $matches, PREG_SET_ORDER);
    file_put_contents(getenv('BENCHMARK_LOG'), 'vegeta target-count=' . count($matches) . PHP_EOL, FILE_APPEND);
    preg_match_all('/^[A-Za-z0-9-]+:\s*.*$/m', file_get_contents($options['-targets']), $headers);
    foreach ($headers[0] as $header) {
        file_put_contents(getenv('BENCHMARK_LOG'), 'vegeta target-header=' . $header . PHP_EOL, FILE_APPEND);
    }
    $records = [];
    foreach ($matches as $sequence => $match) $records[] = ['method' => $match[1], 'url' => $match[2], 'seq' => $sequence];
    file_put_contents($options['-output'], json_encode(['name' => $options['-name'], 'records' => $records]));
    exit(0);
}
if ($command === 'encode') {
    file_put_contents(getenv('BENCHMARK_LOG'), 'vegeta encode -to=json' . PHP_EOL, FILE_APPEND);
    foreach ($args as $path) {
        if (!is_file($path)) continue;
        $attack = json_decode((string) file_get_contents($path), true);
        if (!is_array($attack) || !isset($attack['name'], $attack['records'])) exit(20);
        preg_match('/^(cold|hot)-(enabled|disabled)-r(\d+)-t(\d+)$/', $attack['name'], $parts);
        $phase = $parts[1] ?? '';
        $state = $parts[2] ?? '';
        $round = (int) ($parts[3] ?? 0);
        $baseLatency = $phase === 'cold'
            ? ($state === 'disabled' ? 300000000 : 200000000)
            : ($state === 'disabled' ? 150000000 : 100000000);
        foreach ($attack['records'] as $record) {
            echo json_encode([
                'method' => $record['method'],
                'url' => $record['url'],
                'latency' => $baseLatency + $round * 10000000
                    + ($state === 'enabled' && getenv('BENCHMARK_WAIT_AFTER_TRIGGER') === '1' ? 3000000000 : 0),
                'code' => $round === 1 ? 500 : 200,
                'error' => $round === 1 ? 'injected failure' : '',
                'attack' => $attack['name'],
                'seq' => $record['seq'],
            ]), PHP_EOL;
        }
    }
    exit(0);
}
exit(3);
PHP;
    $vegeta = str_replace('__PHP_BINARY__', PHP_BINARY, $vegeta);
    file_put_contents($bin . '/vegeta', $vegeta);
    chmod($bin . '/vegeta', 0700);

    return $root;
}

function allocateBenchmarkSchedulerPort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if (false === $socket) {
        throw new RuntimeException('Could not allocate a local scheduler test port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $separator = strrpos((string) $address, ':');
    if ($separator === false) {
        throw new RuntimeException('Could not read the allocated scheduler test port.');
    }
    return (int) substr($address, $separator + 1);
}

function readBenchmarkSchedulerPort(string $root): int
{
    $port = file_get_contents($root . '/var/energetic/scheduler/test-port');
    if (false === $port || !ctype_digit(trim($port))) {
        throw new RuntimeException('Benchmark fixture scheduler port is invalid.');
    }
    return (int) trim($port);
}

function startBenchmarkFixtureScheduler(string $root, string $log)
{
    $worker = $root . '/vendor/energetic/m2-energetic/bin/m2energetic-scheduler-worker.php';
    $port = readBenchmarkSchedulerPort($root);
    $command = sprintf(
        'MAGE_ROOT=%s BENCHMARK_SCHEDULER_PORT=%s BENCHMARK_LOG=%s %s %s >/dev/null 2>&1 &',
        escapeshellarg($root),
        escapeshellarg((string) $port),
        escapeshellarg($log),
        escapeshellarg(PHP_BINARY),
        escapeshellarg($worker)
    );
    exec($command);

    for ($attempt = 0; $attempt < 100; $attempt++) {
        if (is_file($root . '/var/energetic/scheduler/process.pid')) {
            $pid = readBenchmarkSchedulerPid($root);
            $socket = @stream_socket_client(
                'tcp://127.0.0.1:' . $port,
                $errorCode,
                $errorMessage,
                0.1
            );
            if (is_resource($socket)) {
                fclose($socket);
                return $root;
            }
        }
        usleep(10000);
    }

    if (is_file($root . '/var/energetic/scheduler/process.pid')) {
        $pid = readBenchmarkSchedulerPid($root);
        if (function_exists('posix_kill')) {
            @posix_kill($pid, SIGTERM);
        }
    }
    throw new RuntimeException('Scheduler fixture did not become ready.');
}

function readBenchmarkSchedulerPid(string $root): int
{
    $pid = file_get_contents($root . '/var/energetic/scheduler/process.pid');
    if (false === $pid || !ctype_digit(trim($pid))) {
        throw new RuntimeException('Benchmark fixture scheduler PID is invalid.');
    }
    return (int) trim($pid);
}

function stopBenchmarkFixtureScheduler(string $root): void
{
    $pidFile = $root . '/var/energetic/scheduler/process.pid';
    $pid = is_file($pidFile) ? readBenchmarkSchedulerPid($root) : null;
    if ($pid === null) {
        return;
    }
    if (function_exists('posix_kill') && $pid > 0) {
        @posix_kill($pid, SIGTERM);
    }
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $lock = fopen($root . '/var/energetic/scheduler/process.lock', 'c');
        $stopped = false !== $lock && flock($lock, LOCK_EX | LOCK_NB);
        if ($stopped) {
            flock($lock, LOCK_UN);
        }
        if (is_resource($lock)) {
            fclose($lock);
        }
        if ($stopped) {
            return;
        }
        usleep(10000);
    }
    if (function_exists('posix_kill') && $pid > 0) {
        @posix_kill($pid, SIGKILL);
    }
    throw new RuntimeException('Scheduler fixture did not stop after SIGTERM.');
}

function runBenchmarkFixture(
    string $runner,
    string $root,
    string $bin,
    string $log,
    bool $fail,
    bool $debug = false,
    bool $workerMode = false,
    ?string $repeats = null,
    bool $failModuleDisable = false,
    bool $failDiCompileOnce = false,
    bool $includeCustomerTargets = false,
    bool $blockDiCompile = false,
    bool $blockBenchmark = false,
    bool $failDiCompileRmdirOnce = false,
    bool $failDiCompileRmdirAlways = false,
    bool $waitAfterTrigger = false
): array
{
    $environment = [
        'MAGE_ROOT' => $root,
        'PATH' => $bin,
        'BENCHMARK_LOG' => $log,
        'BENCHMARK_SCHEDULER_PORT' => (string) readBenchmarkSchedulerPort($root),
        'FAIL_ATTACK' => $fail ? '1' : '0',
        'FAIL_MODULE_DISABLE' => $failModuleDisable ? '1' : '0',
        'FAIL_DI_COMPILE_ONCE' => $failDiCompileOnce ? '1' : '0',
        'BLOCK_DI_COMPILE' => $blockDiCompile ? '1' : '0',
        'BLOCK_BENCHMARK' => $blockBenchmark ? '1' : '0',
        'FAIL_DI_COMPILE_RMDIR_ONCE' => $failDiCompileRmdirOnce ? '1' : '0',
        'FAIL_DI_COMPILE_RMDIR_ALWAYS' => $failDiCompileRmdirAlways ? '1' : '0',
        'BENCHMARK_WAIT_AFTER_TRIGGER' => $waitAfterTrigger ? '1' : '0',
    ];
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner)
        . ($debug ? ' --debug' : '')
        . ($workerMode ? ' --worker-mode' : '')
        . ($repeats !== null ? ' --repeats ' . escapeshellarg($repeats) : '')
        . ($includeCustomerTargets ? ' --include-customer-targets' : '');
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
    if (!is_resource($process)) throw new RuntimeException('Cannot launch smoke benchmark.');
    if ($workerMode) {
        fwrite($pipes[0], str_repeat("\n", 10));
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($process), $output];
}

function runBenchmarkFixtureWithInterrupt(
    string $runner,
    string $root,
    string $bin,
    string $log,
    bool $duringDiCompile = false
): array
{
    $environment = [
        'MAGE_ROOT' => $root,
        'PATH' => $bin,
        'BENCHMARK_LOG' => $log,
        'BENCHMARK_SCHEDULER_PORT' => (string) readBenchmarkSchedulerPort($root),
        'FAIL_ATTACK' => '0',
        'FAIL_MODULE_DISABLE' => '0',
        'FAIL_DI_COMPILE_ONCE' => '0',
        'BLOCK_DI_COMPILE' => $duringDiCompile ? '1' : '0',
        'BLOCK_BENCHMARK' => $duringDiCompile ? '0' : '1',
        'FAIL_DI_COMPILE_RMDIR_ONCE' => '0',
    ];
    $process = proc_open(
        'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        $environment
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot launch interrupt smoke benchmark.');
    }

    fclose($pipes[0]);
    $status = proc_get_status($process);
    $startMarker = $duringDiCompile ? 'di-compile-started' : 'benchmark-started';
    $continueMarker = $duringDiCompile ? 'di-compile-continue' : 'benchmark-continue';
    $signalled = false;
    try {
        for ($attempt = 0; $attempt < 500 && !is_file($root . '/app/etc/' . $startMarker); $attempt++) {
            usleep(10000);
        }
        if (!is_file($root . '/app/etc/' . $startMarker)) {
            throw new RuntimeException('Benchmark did not reach the interrupt fixture.');
        }
        if (!function_exists('posix_kill')
            || !posix_kill($status['pid'], SIGINT)
        ) {
            throw new RuntimeException('Could not send SIGINT to the benchmark fixture.');
        }
        $signalled = true;
    } finally {
        file_put_contents($root . '/app/etc/' . $continueMarker, '1');
        if (!$signalled
            && function_exists('posix_kill')
        ) {
            @posix_kill($status['pid'], SIGINT);
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
    }

    return [$exitCode, $output];
}

function removeBenchmarkFixture(string $directory): void
{
    if (!is_dir($directory)) return;
    foreach (scandir($directory) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $directory . '/' . $entry;
        if (is_dir($path) && !is_link($path)) removeBenchmarkFixture($path); else @unlink($path);
    }
    @rmdir($directory);
}

try {
    $root = prepareBenchmarkFixture($fixture, $bin, $log);
    $customerTargets = "GET https://energetic_de.shop.example.test/customer\nCookie: PHPSESSID=fixture-customer-session\nX-Customer-Fixture: customer-target-only\n";
    file_put_contents(
        $root . '/var/energetic/benchmark/targets_customer.txt',
        $customerTargets
    );
    $targets = file_get_contents($root . '/var/energetic/benchmark/targets_guest.txt');
    $schedulerToStop = startBenchmarkFixtureScheduler($root, $log);
    $schedulerProcessesToStop[] = $schedulerToStop;
    [$code, $output] = runBenchmarkFixture($runner, $root, $bin, $log, false);
    assertBenchmark($code === 0, 'Benchmark failed: ' . $output);
    assertBenchmark(
        strpos($output, 'For stable benchmark make sure testing machine is quiet (no high CPU tasks, no high I/O)') !== false,
        'Benchmark did not display the machine-load notice.'
    );
    assertBenchmark(file_get_contents($root . '/var/energetic/benchmark/targets_guest.txt') === $targets, 'Targets were modified.');
    foreach (['Cold requests:', 'Hot requests:', 'All measured cold + hot requests', 'Average latency saved: +100.000 ms/request', 'Average latency saved: +50.000 ms/request', 'Average latency saved: +75.000 ms/request', 'fastest-per-URL mean'] as $expected) {
        assertBenchmark(strpos($output, $expected) !== false, 'Missing summary field: ' . $expected);
    }
    $waitAfterTriggerFixture = $fixture . '-wait-after-trigger';
    $waitAfterTriggerBin = $waitAfterTriggerFixture . '/bin';
    $waitAfterTriggerLog = $waitAfterTriggerFixture . '/commands.log';
    $waitAfterTriggerRoot = prepareBenchmarkFixture(
        $waitAfterTriggerFixture,
        $waitAfterTriggerBin,
        $waitAfterTriggerLog
    );
    [$waitAfterTriggerCode, $waitAfterTriggerOutput] = runBenchmarkFixture(
        $runner,
        $waitAfterTriggerRoot,
        $waitAfterTriggerBin,
        $waitAfterTriggerLog,
        false,
        false,
        false,
        null,
        false,
        false,
        false,
        false,
        false,
        false,
        false,
        true
    );
    assertBenchmark(
        $waitAfterTriggerCode === 0,
        'Benchmark failed with wait_after_trigger enabled: ' . $waitAfterTriggerOutput
    );
    foreach ([
        'Energetic enabled (measured): fastest-per-URL mean across 10 rounds 3220.000 ms/request',
        'Energetic enabled (adjusted for wait_after_trigger): fastest-per-URL mean across 10 rounds 220.000 ms/request',
        'Average latency saved (adjusted): +100.000 ms/request',
        'Energetic enabled (measured): fastest-per-URL mean across 10 rounds 3120.000 ms/request',
        'Energetic enabled (adjusted for wait_after_trigger): fastest-per-URL mean across 10 rounds 120.000 ms/request',
        'Average latency saved (adjusted): +50.000 ms/request',
        'Energetic enabled (measured): fastest-per-URL mean across 10 rounds 3170.000 ms/request',
        'Energetic enabled (adjusted for wait_after_trigger): fastest-per-URL mean across 10 rounds 170.000 ms/request',
        'Average latency saved (adjusted): +75.000 ms/request',
    ] as $expected) {
        assertBenchmark(
            strpos($waitAfterTriggerOutput, $expected) !== false,
            'Missing wait_after_trigger-adjusted summary field: ' . $expected
        );
    }
    foreach ([
        'Cold benchmark with Energetic disabled',
        'Cold benchmark with Energetic enabled',
        'Hot benchmark with Energetic disabled',
        'Hot benchmark with Energetic enabled',
    ] as $phaseTitle) {
        assertBenchmark(strpos($output, $phaseTitle) === false, 'Non-debug output included phase title: ' . $phaseTitle);
    }
    assertBenchmark(strpos($output, 'PROGRESS 84/84') !== false, 'Progress bar did not complete the expected 84 ticks.');
    $commands = file_get_contents($log);
    assertBenchmark(strpos($commands, 'curl -q -sS -o /dev/null -L -k') !== false, 'Home page curl warming missing.');
    assertBenchmark(
        strpos($commands, 'https://energetic_cz.shop.example.test/') !== false
        && strpos($commands, 'https://energetic_de.shop.example.test/') !== false,
        'Home page warming must include the stores represented in target URLs.'
    );
    assertBenchmark(
        strpos($commands, 'https://default.shop.example.test/') === false
        && strpos($commands, 'https://admin.shop.example.test/') === false,
        'Home page warming included a store absent from target URLs.'
    );
    assertBenchmark(strpos($commands, 'vegeta attack -lazy') !== false, 'Vegeta attack missing.');
    $attackCount = preg_match_all('/^vegeta attack -lazy /m', $commands);
    preg_match_all('/^vegeta target-count=(\d+)$/m', $commands, $targetCountMatches);
    assertBenchmark(count($targetCountMatches[1]) === $attackCount, 'A Vegeta attack did not record its target count.');
    $invalidTargetCounts = array_filter(
        $targetCountMatches[1],
        static function ($count) { return $count !== '1'; }
    );
    assertBenchmark(
        count($invalidTargetCounts) === 0,
        'Each Vegeta attack must contain exactly one target; observed counts: '
        . implode(',', array_unique($targetCountMatches[1]))
    );
    assertBenchmark(
        substr_count($commands, 'vegeta target-header=X-Benchmark-Fixture: preserved') === 42,
        'Headers were not preserved in every single-target Vegeta attack.'
    );
    assertBenchmark(
        strpos($commands, 'vegeta target-header=X-Customer-Fixture: customer-target-only') === false,
        'Customer targets were included without --include-customer-targets.'
    );
    assertBenchmark(
        $attackCount === 84,
        'Expected a separate Vegeta attack for every target, measured round and hot warm-up.'
    );
    assertBenchmark(substr_count($commands, 'vegeta encode -to=json') === 8, 'Per-request latency results were not decoded for both states and phases.');
    assertBenchmark(strpos($output, 'failed samples 2') !== false, 'Failed requests were not reported or excluded from the fastest successful latency.');
    assertBenchmark(
        strpos($output, 'Cold requests:') !== false && strpos($output, 'Hot requests:') !== false,
        'samples.txt must take precedence over benchmark metadata.'
    );
    assertBenchmark(
        strpos($commands, 'old-customer-target') === false,
        'Disabled benchmark metadata groups must not run stale customer targets.'
    );
    assertBenchmark(strpos($output, 'measured samples 20; failed samples 2') !== false, 'Each target was not measured exactly ten times per phase.');
    assertBenchmark(strpos($commands, 'magento module:status Energetic_M2Energetic --no-ansi') !== false, 'Module status was not read.');
    assertBenchmark(strpos($commands, 'magento module:disable Energetic_M2Energetic') !== false, 'Energetic disable command missing.');
    assertBenchmark(strpos($commands, 'magento module:enable Energetic_M2Energetic') !== false, 'Energetic enable command missing.');
    assertBenchmark(substr_count($commands, 'magento setup:di:compile') === 4, 'Expected one DI compile after each batch of module-state changes.');
    $commandLines = array_values(array_filter(array_map('trim', explode("\n", $commands))));
    $stateChangeCommands = array_values(array_filter(
        $commandLines,
        static function (string $commandLine): bool {
            return preg_match('/^magento module:(enable|disable) Energetic_M2Energetic(?:Collector)?$/', $commandLine)
                || $commandLine === 'magento setup:di:compile';
        }
    ));
    assertBenchmark(
        $stateChangeCommands === [
            'magento module:disable Energetic_M2EnergeticCollector',
            'magento module:disable Energetic_M2Energetic',
            'magento setup:di:compile',
            'magento module:enable Energetic_M2Energetic',
            'magento module:enable Energetic_M2EnergeticCollector',
            'magento setup:di:compile',
            'magento module:disable Energetic_M2EnergeticCollector',
            'magento module:disable Energetic_M2Energetic',
            'magento setup:di:compile',
            'magento module:enable Energetic_M2Energetic',
            'magento module:enable Energetic_M2EnergeticCollector',
            'magento setup:di:compile',
        ],
        'DI must compile once after all state changes in each benchmark/recovery transition.'
    );
    assertBenchmark(
        substr_count($commands, "cron-lock-held=yes\n")
            === substr_count($commands, 'magento '),
        'Magento Energetic cron lock was not held through every state transition and recovery command.'
    );
    assertBenchmark(
        substr_count($commands, "cron-lock-held-during-attack=yes\n") === 84,
        'Magento Energetic cron lock was not held during every benchmark attack.'
    );
    assertBenchmark(
        substr_count($commands, "scheduler-started\n") === 3
        && substr_count($commands, "scheduler-stopped\n") === 2,
        sprintf(
            'Scheduler lifecycle was not synchronized with benchmark transitions and restoration: starts=%d, stops=%d.',
            substr_count($commands, "scheduler-started\n"),
            substr_count($commands, "scheduler-stopped\n")
        )
    );
    assertBenchmark(
        substr_count($commands, 'vegeta attack -lazy ') === 84,
        'Scheduler availability fixture did not exercise all benchmark attacks.'
    );
    assertBenchmark(
        is_file($root . '/var/energetic/scheduler/process.pid')
        && !is_file($root . '/var/energetic/benchmark/run_benchmark.recovery.json'),
        'The original running scheduler state was not restored after benchmark completion.'
    );
    assertBenchmark(
        substr_count($commands, "scheduler-started\n")
            === substr_count($commands, "scheduler-stopped\n") + 1,
        'Scheduler lifecycle did not return to its initial running state.'
    );
    $cronLockAfterBenchmark = fopen($root . '/var/energetic/scheduler/cron.lock', 'c');
    assertBenchmark(
        false !== $cronLockAfterBenchmark
        && flock($cronLockAfterBenchmark, LOCK_EX | LOCK_NB),
        'Magento Energetic cron lock was not released after state restoration.'
    );
    flock($cronLockAfterBenchmark, LOCK_UN);
    fclose($cronLockAfterBenchmark);
    stopBenchmarkFixtureScheduler($schedulerToStop);
    unset($schedulerProcessesToStop[array_search($schedulerToStop, $schedulerProcessesToStop, true)]);
    assertBenchmark(strpos($output, 'Executing ') === false, 'Debug command output appeared without --debug.');
    assertBenchmark(
        file_get_contents($root . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=1\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=1\n",
        'Original module states were not restored.'
    );

    $schedulerFailureFixture = $fixture . '-scheduler-failure';
    $schedulerFailureBin = $schedulerFailureFixture . '/bin';
    $schedulerFailureLog = $schedulerFailureFixture . '/commands.log';
    $schedulerFailureRoot = prepareBenchmarkFixture(
        $schedulerFailureFixture,
        $schedulerFailureBin,
        $schedulerFailureLog
    );
    $schedulerFailureProcess = startBenchmarkFixtureScheduler(
        $schedulerFailureRoot,
        $schedulerFailureLog
    );
    $schedulerProcessesToStop[] = $schedulerFailureProcess;
    [$schedulerFailureCode, $schedulerFailureOutput] = runBenchmarkFixture(
        $runner,
        $schedulerFailureRoot,
        $schedulerFailureBin,
        $schedulerFailureLog,
        true
    );
    assertBenchmark(
        $schedulerFailureCode !== 0
        && strpos($schedulerFailureOutput, 'Vegeta attack failed') !== false,
        'Injected benchmark failure did not propagate.'
    );
    assertBenchmark(
        is_file($schedulerFailureRoot . '/var/energetic/scheduler/process.pid')
        && !is_file($schedulerFailureRoot . '/var/energetic/benchmark/run_benchmark.recovery.json'),
        'Scheduler state was not restored after a benchmark failure.'
    );
    $schedulerFailureCronLock = fopen(
        $schedulerFailureRoot . '/var/energetic/scheduler/cron.lock',
        'c'
    );
    assertBenchmark(
        false !== $schedulerFailureCronLock
        && flock($schedulerFailureCronLock, LOCK_EX | LOCK_NB),
        'Magento Energetic cron lock remained held after a benchmark failure.'
    );
    flock($schedulerFailureCronLock, LOCK_UN);
    fclose($schedulerFailureCronLock);
    stopBenchmarkFixtureScheduler($schedulerFailureProcess);
    unset($schedulerProcessesToStop[array_search($schedulerFailureProcess, $schedulerProcessesToStop, true)]);

    $customerTargetsFixture = $fixture . '-with-customer-targets';
    $customerTargetsBin = $customerTargetsFixture . '/bin';
    $customerTargetsLog = $customerTargetsFixture . '/commands.log';
    $customerTargetsRoot = prepareBenchmarkFixture(
        $customerTargetsFixture,
        $customerTargetsBin,
        $customerTargetsLog
    );
    file_put_contents(
        $customerTargetsRoot . '/var/energetic/benchmark/targets_customer.txt',
        $customerTargets
    );
    file_put_contents(
        $customerTargetsRoot . '/var/energetic/samples/catalog_product_view/samples.txt',
        "guest: yes\ncustomer: no\ncold_requests: yes\nhot_requests: yes\n"
    );
    [$customerTargetsCode, $customerTargetsOutput] = runBenchmarkFixture(
        $runner,
        $customerTargetsRoot,
        $customerTargetsBin,
        $customerTargetsLog,
        false,
        false,
        false,
        null,
        false,
        false,
        true
    );
    assertBenchmark($customerTargetsCode === 0, 'Benchmark failed with --include-customer-targets: ' . $customerTargetsOutput);
    assertBenchmark(strpos($customerTargetsOutput, 'PROGRESS 126/126') !== false, 'Customer targets did not contribute their progress ticks.');
    assertBenchmark(strpos($customerTargetsOutput, 'measured samples 30; failed samples 3') !== false, 'Customer target was not included in measured variations.');
    $customerTargetCommands = file_get_contents($customerTargetsLog);
    assertBenchmark(substr_count($customerTargetCommands, 'vegeta attack -lazy ') === 126, 'Customer target was not included in all measured and warm-up attacks.');
    assertBenchmark(
        substr_count($customerTargetCommands, 'vegeta target-header=X-Customer-Fixture: customer-target-only') === 42,
        'Customer target headers were not passed through every expected attack.'
    );

    $customRepeatsFixture = $fixture . '-custom-repeats';
    $customRepeatsBin = $customRepeatsFixture . '/bin';
    $customRepeatsLog = $customRepeatsFixture . '/commands.log';
    $customRepeatsRoot = prepareBenchmarkFixture(
        $customRepeatsFixture,
        $customRepeatsBin,
        $customRepeatsLog
    );
    [$customRepeatsCode, $customRepeatsOutput] = runBenchmarkFixture(
        $runner,
        $customRepeatsRoot,
        $customRepeatsBin,
        $customRepeatsLog,
        false,
        false,
        false,
        '3'
    );
    assertBenchmark($customRepeatsCode === 0, 'Benchmark failed with --repeats 3: ' . $customRepeatsOutput);
    assertBenchmark(strpos($customRepeatsOutput, 'PROGRESS 28/28') !== false, 'Custom repeat count did not set the expected 28 progress ticks.');
    assertBenchmark(strpos($customRepeatsOutput, 'measured samples 6; failed samples 2') !== false, 'Custom repeat count was not used in measured requests.');
    assertBenchmark(substr_count(file_get_contents($customRepeatsLog), 'vegeta attack -lazy ') === 28, '--repeats 3 did not control the number of Vegeta attacks.');

    $invalidRepeatsProcess = proc_open(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' --repeats 0',
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $invalidRepeatsPipes,
        $root
    );
    assertBenchmark(is_resource($invalidRepeatsProcess), 'Cannot launch invalid --repeats smoke check.');
    fclose($invalidRepeatsPipes[0]);
    $invalidRepeatsOutput = stream_get_contents($invalidRepeatsPipes[1])
        . stream_get_contents($invalidRepeatsPipes[2]);
    fclose($invalidRepeatsPipes[1]);
    fclose($invalidRepeatsPipes[2]);
    assertBenchmark(proc_close($invalidRepeatsProcess) === 2, 'Non-positive --repeats was not rejected as an option error.');
    assertBenchmark(strpos($invalidRepeatsOutput, '--repeats must be a positive integer.') !== false, 'Invalid --repeats error was not explained.');

    $moduleFailureFixture = $fixture . '-module-failure';
    $moduleFailureBin = $moduleFailureFixture . '/bin';
    $moduleFailureLog = $moduleFailureFixture . '/commands.log';
    $moduleFailureRoot = prepareBenchmarkFixture(
        $moduleFailureFixture,
        $moduleFailureBin,
        $moduleFailureLog
    );
    [$moduleFailureCode, $moduleFailureOutput] = runBenchmarkFixture(
        $runner,
        $moduleFailureRoot,
        $moduleFailureBin,
        $moduleFailureLog,
        false,
        false,
        false,
        null,
        true
    );
    assertBenchmark($moduleFailureCode !== 0, 'Injected module:disable failure unexpectedly succeeded.');
    assertBenchmark(
        strpos($moduleFailureOutput, 'Command exit code: 2.') !== false
        && strpos($moduleFailureOutput, 'Injected module:disable failure detail') !== false,
        'Magento CLI failure output was not included in the benchmark error.'
    );

    $diCompileFailureFixture = $fixture . '-di-compile-failure';
    $diCompileFailureBin = $diCompileFailureFixture . '/bin';
    $diCompileFailureLog = $diCompileFailureFixture . '/commands.log';
    $diCompileFailureRoot = prepareBenchmarkFixture(
        $diCompileFailureFixture,
        $diCompileFailureBin,
        $diCompileFailureLog
    );
    [$diCompileFailureCode, $diCompileFailureOutput] = runBenchmarkFixture(
        $runner,
        $diCompileFailureRoot,
        $diCompileFailureBin,
        $diCompileFailureLog,
        false,
        false,
        false,
        null,
        false,
        true
    );
    assertBenchmark($diCompileFailureCode !== 0, 'Injected setup:di:compile failure unexpectedly succeeded.');
    assertBenchmark(
        strpos($diCompileFailureOutput, 'Magento exit status: 3.') !== false
        && strpos($diCompileFailureOutput, 'Injected setup:di:compile stdout detail') !== false
        && strpos($diCompileFailureOutput, 'Injected setup:di:compile stderr detail') !== false,
        'setup:di:compile failure output was not included in the benchmark error.'
    );
    assertBenchmark(
        file_get_contents($diCompileFailureRoot . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=1\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=1\n",
        'Original module states were not restored after setup:di:compile failure.'
    );

    $diCompileRmdirFixture = $fixture . '-di-compile-rmdir-retry';
    $diCompileRmdirBin = $diCompileRmdirFixture . '/bin';
    $diCompileRmdirLog = $diCompileRmdirFixture . '/commands.log';
    $diCompileRmdirRoot = prepareBenchmarkFixture(
        $diCompileRmdirFixture,
        $diCompileRmdirBin,
        $diCompileRmdirLog
    );
    [$diCompileRmdirCode, $diCompileRmdirOutput] = runBenchmarkFixture(
        $runner,
        $diCompileRmdirRoot,
        $diCompileRmdirBin,
        $diCompileRmdirLog,
        false,
        false,
        false,
        '2',
        false,
        false,
        false,
        false,
        false,
        true
    );
    assertBenchmark(
        $diCompileRmdirCode === 0,
        'Benchmark did not recover from one transient generated/code rmdir error: ' . $diCompileRmdirOutput
    );
    $diCompileRmdirCommands = file_get_contents($diCompileRmdirLog);
    assertBenchmark(
        substr_count($diCompileRmdirCommands, 'magento setup:di:compile') === 5,
        'A single transient rmdir failure must add exactly one retry to the module-state transitions.'
    );
    assertBenchmark(
        file_get_contents($diCompileRmdirRoot . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=1\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=1\n",
        'Original module states were not restored after transient DI compile retry.'
    );
    assertBenchmark(
        strpos($diCompileRmdirOutput, 'Warning!rmdir') === false,
        'Transient rmdir compile failure should be recovered without surfacing the initial warning.'
    );

    $diCompileRmdirPersistentFixture = $fixture . '-di-compile-rmdir-persistent';
    $diCompileRmdirPersistentBin = $diCompileRmdirPersistentFixture . '/bin';
    $diCompileRmdirPersistentLog = $diCompileRmdirPersistentFixture . '/commands.log';
    $diCompileRmdirPersistentRoot = prepareBenchmarkFixture(
        $diCompileRmdirPersistentFixture,
        $diCompileRmdirPersistentBin,
        $diCompileRmdirPersistentLog
    );
    [$diCompileRmdirPersistentCode, $diCompileRmdirPersistentOutput] = runBenchmarkFixture(
        $runner,
        $diCompileRmdirPersistentRoot,
        $diCompileRmdirPersistentBin,
        $diCompileRmdirPersistentLog,
        false,
        false,
        false,
        '1',
        false,
        false,
        false,
        false,
        false,
        true,
        true
    );
    assertBenchmark(
        $diCompileRmdirPersistentCode !== 0,
        'Persistent generated/code rmdir failures must fail after the single retry.'
    );
    $diCompileRmdirPersistentCommands = file_get_contents($diCompileRmdirPersistentLog);
    assertBenchmark(
        substr_count($diCompileRmdirPersistentCommands, 'magento setup:di:compile') === 4,
        'A persistent generated/code rmdir failure exceeded one retry for the failed transition and one retry for recovery.'
    );
    assertBenchmark(
        strpos($diCompileRmdirPersistentOutput, 'Warning!rmdir') !== false,
        'The final generated/code rmdir failure details were not surfaced.'
    );
    assertBenchmark(
        file_get_contents($diCompileRmdirPersistentRoot . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=1\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=1\n",
        'Original module states were not restored after the retry also failed.'
    );

    $missingCollectorFixture = $fixture . '-missing-collector';
    $missingCollectorBin = $missingCollectorFixture . '/bin';
    $missingCollectorLog = $missingCollectorFixture . '/commands.log';
    $missingCollectorRoot = prepareBenchmarkFixture(
        $missingCollectorFixture,
        $missingCollectorBin,
        $missingCollectorLog,
        true,
        null,
        false
    );
    [$missingCollectorCode, $missingCollectorOutput] = runBenchmarkFixture(
        $runner,
        $missingCollectorRoot,
        $missingCollectorBin,
        $missingCollectorLog,
        false
    );
    assertBenchmark($missingCollectorCode === 0, 'Benchmark failed when optional Collector module is absent: ' . $missingCollectorOutput);
    $missingCollectorCommands = file_get_contents($missingCollectorLog);
    assertBenchmark(strpos($missingCollectorCommands, 'magento module:disable Energetic_M2EnergeticCollector') !== false, 'Optional Collector disable was not attempted.');
    assertBenchmark(strpos($missingCollectorCommands, 'magento module:enable Energetic_M2EnergeticCollector') !== false, 'Optional Collector enable was not attempted.');
    assertBenchmark(substr_count($missingCollectorCommands, 'magento setup:di:compile') === 4, 'Absent Collector module should not trigger DI compiles.');
    assertBenchmark(
        file_get_contents($missingCollectorRoot . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=1\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=1\n",
        'Original required module state was not restored when Collector is absent.'
    );

    [$debugCode, $debugOutput] = runBenchmarkFixture($runner, $root, $bin, $log, false, true);
    assertBenchmark($debugCode === 0, 'Benchmark failed with --debug: ' . $debugOutput);
    assertBenchmark(strpos($debugOutput, 'Executing ') !== false, 'Debug command start output is missing.');
    assertBenchmark(strpos($debugOutput, 'Finished ') !== false, 'Debug command completion output is missing.');
    foreach ([
        'Cold benchmark with Energetic disabled',
        'Cold benchmark with Energetic enabled',
        'Hot benchmark with Energetic disabled',
        'Hot benchmark with Energetic enabled',
    ] as $phaseTitle) {
        assertBenchmark(strpos($debugOutput, $phaseTitle) !== false, 'Debug output is missing phase title: ' . $phaseTitle);
    }
    assertBenchmark(strpos($debugOutput, 'PROGRESS ') === false, 'Debug output unexpectedly included the progress bar.');
    assertBenchmark(
        preg_match('/^Executing .*module:disable.*Energetic_M2Energetic/m', $debugOutput) === 1,
        'Debug command start output for module-state changes is missing.'
    );
    assertBenchmark(
        preg_match('/^Finished .*module:disable.*Energetic_M2Energetic/m', $debugOutput) === 1,
        'Debug command completion output for module-state changes is missing.'
    );

    $singleStoreFixture = $fixture . '-single-store-target';
    $singleStoreLog = $singleStoreFixture . '/commands.log';
    $singleStoreTargets = "GET https://energetic_cz.shop.example.test/a\nX-Benchmark-Fixture: preserved\n";
    $singleStoreRoot = prepareBenchmarkFixture(
        $singleStoreFixture,
        $singleStoreFixture . '/bin',
        $singleStoreLog,
        true,
        $singleStoreTargets
    );
    [$singleStoreCode, $singleStoreOutput] = runBenchmarkFixture(
        $runner,
        $singleStoreRoot,
        $singleStoreFixture . '/bin',
        $singleStoreLog,
        false
    );
    assertBenchmark($singleStoreCode === 0, 'Single-store target benchmark failed: ' . $singleStoreOutput);
    $singleStoreCommands = file_get_contents($singleStoreLog);
    assertBenchmark(
        strpos($singleStoreCommands, 'https://energetic_cz.shop.example.test/') !== false
        && strpos($singleStoreCommands, 'https://energetic_de.shop.example.test/') === false
        && strpos($singleStoreCommands, 'https://default.shop.example.test/') === false,
        'Home page warming did not restrict itself to the store represented by the target URL.'
    );

    $missingCustomerFixture = $fixture . '-missing-customer-target';
    $missingCustomerRoot = prepareBenchmarkFixture(
        $missingCustomerFixture,
        $missingCustomerFixture . '/bin',
        $missingCustomerFixture . '/commands.log'
    );
    file_put_contents(
        $missingCustomerRoot . '/var/energetic/samples/catalog_product_view/samples.txt',
        "guest: yes\ncustomer: yes\ncold_requests: yes\nhot_requests: yes\n"
    );
    [$missingCustomerCode, $missingCustomerOutput] = runBenchmarkFixture(
        $runner,
        $missingCustomerRoot,
        $missingCustomerFixture . '/bin',
        $missingCustomerFixture . '/commands.log',
        false,
        false,
        false,
        null,
        false,
        false,
        true
    );
    assertBenchmark(
        $missingCustomerCode === 0,
        'Benchmark failed when targets_customer.txt is missing: ' . $missingCustomerOutput
    );
    assertBenchmark(strpos($missingCustomerOutput, 'Skipping customer benchmarks: targets_customer.txt is missing.') !== false, 'Opted-in customer target should be skipped when its file is missing.');
    assertBenchmark(strpos($missingCustomerOutput, 'PROGRESS 84/84') !== false, 'Missing customer target changed progress accounting.');

    [$workerModeCode, $workerModeOutput] = runBenchmarkFixture(
        $runner,
        $root,
        $bin,
        $log,
        false,
        false,
        true
    );
    assertBenchmark($workerModeCode === 0, 'Benchmark failed with --worker-mode: ' . $workerModeOutput);
    assertBenchmark(
        substr_count(
            $workerModeOutput,
            'Now restart your worker mode application (e.g. FrankenPHP container) and press Enter'
        ) === 4,
        'Worker-mode restart prompt was not shown once after each compiled module-state batch.'
    );

    $disabledFixture = $fixture . '-initially-disabled';
    $disabledBin = $disabledFixture . '/bin';
    $disabledLog = $disabledFixture . '/commands.log';
    $disabledRoot = prepareBenchmarkFixture($disabledFixture, $disabledBin, $disabledLog, false);
    [$disabledCode, $disabledOutput] = runBenchmarkFixture($runner, $disabledRoot, $disabledBin, $disabledLog, false);
    assertBenchmark($disabledCode === 0, 'Benchmark failed with Energetic initially disabled: ' . $disabledOutput);
    assertBenchmark(
        file_get_contents($disabledRoot . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=0\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=0\n",
        'Initially disabled module states were not restored.'
    );

    $failureFixture = $fixture . '-failure';
    $failureRoot = prepareBenchmarkFixture($failureFixture, $failureFixture . '/bin', $failureFixture . '/commands.log');
    $failureModuleState = file_get_contents($failureRoot . '/app/etc/config.php.state');
    [$failureCode, $failureOutput] = runBenchmarkFixture($runner, $failureRoot, $failureFixture . '/bin', $failureFixture . '/commands.log', true);
    assertBenchmark($failureCode !== 0, 'Injected Vegeta failure unexpectedly succeeded.');
    assertBenchmark(
        file_get_contents($failureRoot . '/app/etc/config.php.state') === $failureModuleState,
        'Failure did not restore the original module states.'
    );
    assertBenchmark(strpos($failureOutput, 'Vegeta attack failed') !== false, 'Injected failure was not reported.');

    $interruptFixture = $fixture . '-interrupt';
    $interruptBin = $interruptFixture . '/bin';
    $interruptLog = $interruptFixture . '/commands.log';
    $interruptRoot = prepareBenchmarkFixture($interruptFixture, $interruptBin, $interruptLog);
    [$interruptCode, $interruptOutput] = runBenchmarkFixtureWithInterrupt(
        $runner,
        $interruptRoot,
        $interruptBin,
        $interruptLog
    );
    assertBenchmark($interruptCode !== 0, 'SIGINT did not stop the benchmark.');
    assertBenchmark(
        file_get_contents($interruptRoot . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=1\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=1\n",
        'SIGINT did not restore the original module states.'
    );
    assertBenchmark(
        !is_file($interruptRoot . '/var/energetic/benchmark/run_benchmark.recovery.json'),
        'SIGINT recovery left the recovery marker behind.'
    );
    assertBenchmark(
        substr_count(file_get_contents($interruptLog), 'magento setup:di:compile') === 2,
        'SIGINT recovery did not compile DI once for benchmark transition and once for restoration.'
    );
    $abortNoticePosition = strpos($interruptOutput, 'Aborted via Ctrl+C');
    $restoreNoticePosition = strpos($interruptOutput, 'Restoring modules states');
    assertBenchmark(
        false !== $abortNoticePosition
        && false !== $restoreNoticePosition
        && $abortNoticePosition < $restoreNoticePosition,
        'Ctrl+C notice must be printed before the SIGINT restoration notice.'
    );
    assertBenchmark(strpos($interruptOutput, 'SIGINT') !== false, 'SIGINT interruption was not reported.');

    $compileInterruptFixture = $fixture . '-compile-interrupt';
    $compileInterruptBin = $compileInterruptFixture . '/bin';
    $compileInterruptLog = $compileInterruptFixture . '/commands.log';
    $compileInterruptRoot = prepareBenchmarkFixture(
        $compileInterruptFixture,
        $compileInterruptBin,
        $compileInterruptLog
    );
    [$compileInterruptCode, $compileInterruptOutput] = runBenchmarkFixtureWithInterrupt(
        $runner,
        $compileInterruptRoot,
        $compileInterruptBin,
        $compileInterruptLog,
        true
    );
    assertBenchmark($compileInterruptCode !== 0, 'SIGINT during DI compilation did not stop the benchmark.');
    assertBenchmark(
        file_get_contents($compileInterruptRoot . '/app/etc/config.php.state')
            === "ENERGETIC_M2ENERGETIC_ENABLED=1\nENERGETIC_M2ENERGETICCOLLECTOR_ENABLED=1\n",
        'SIGINT during DI compilation did not restore the original module states.'
    );
    assertBenchmark(
        substr_count(file_get_contents($compileInterruptLog), 'magento setup:di:compile') === 2,
        'SIGINT during DI compilation did not compile once for transition and once for restoration.'
    );
    assertBenchmark(
        strpos($compileInterruptOutput, 'SIGINT') !== false,
        'SIGINT during DI compilation was not reported.'
    );
    assertBenchmark(
        strpos($compileInterruptOutput, 'Aborted via Ctrl+C') !== false
        && strpos($compileInterruptOutput, 'Aborted via Ctrl+C') < strpos($compileInterruptOutput, 'Restoring modules states')
        &&
        strpos($compileInterruptOutput, 'Restoring modules states') !== false,
        'Ctrl+C notice must precede the SIGINT restoration notice during DI compilation.'
    );

    $metadataFixture = $fixture . '-metadata-fallback';
    $metadataBin = $metadataFixture . '/bin';
    $metadataLog = $metadataFixture . '/commands.log';
    $metadataRoot = prepareBenchmarkFixture($metadataFixture, $metadataBin, $metadataLog);
    file_put_contents(
        $metadataRoot . '/var/energetic/benchmark/targets_customer.txt',
        "GET https://energetic_cz.shop.example.test/old-customer-target\n"
    );
    unlink($metadataRoot . '/var/energetic/samples/catalog_product_view/samples.txt');
    file_put_contents(
        $metadataRoot . '/var/energetic/benchmark/metadata.txt',
        "guest: yes\ncustomer: no\ncold_requests: yes\nhot_requests: no\n"
    );
    [$metadataCode, $metadataOutput] = runBenchmarkFixture(
        $runner,
        $metadataRoot,
        $metadataBin,
        $metadataLog,
        false,
        false,
        false,
        '2'
    );
    assertBenchmark($metadataCode === 0, 'Benchmark failed to read metadata when samples.txt is absent: ' . $metadataOutput);
    assertBenchmark(strpos($metadataOutput, 'Cold requests:') !== false, 'Metadata cold request setting was not used.');
    assertBenchmark(strpos($metadataOutput, 'Hot requests:') === false, 'Metadata hot request setting was ignored.');
    assertBenchmark(strpos($metadataOutput, 'PROGRESS 8/8') !== false, 'Metadata phases did not control progress accounting.');
    $metadataCommands = file_get_contents($metadataLog);
    assertBenchmark(substr_count($metadataCommands, 'vegeta attack -lazy ') === 8, 'Metadata phase selection did not control Vegeta attacks.');
    assertBenchmark(strpos($metadataCommands, 'hot-') === false, 'Hot attacks ran despite metadata disabling hot requests.');
    assertBenchmark(
        strpos($metadataCommands, 'old-customer-target') === false,
        'Metadata that disables customer targets must not run an existing customer target file.'
    );
    file_put_contents(
        $metadataRoot . '/var/energetic/benchmark/metadata.txt',
        "guest: yes\ncustomer: no\ncold_requests: yes\n"
    );
    [$invalidMetadataCode, $invalidMetadataOutput] = runBenchmarkFixture(
        $runner,
        $metadataRoot,
        $metadataBin,
        $metadataLog,
        false
    );
    assertBenchmark($invalidMetadataCode !== 0, 'Incomplete benchmark metadata unexpectedly passed validation.');
    assertBenchmark(
        strpos($invalidMetadataOutput, 'Benchmark metadata must define hot_requests.') !== false,
        'Incomplete benchmark metadata error was not explained.'
    );
    file_put_contents(
        $metadataRoot . '/var/energetic/samples/catalog_product_view/samples.txt',
        "guest: no\ncustomer: no\ncold_requests: yes\nhot_requests: no\n"
    );
    [$samplesPrecedenceCode, $samplesPrecedenceOutput] = runBenchmarkFixture(
        $runner,
        $metadataRoot,
        $metadataBin,
        $metadataLog,
        false,
        false,
        false,
        '2'
    );
    assertBenchmark(
        $samplesPrecedenceCode !== 0
        && strpos($samplesPrecedenceOutput, 'No guest targets are enabled') !== false,
        'Existing samples.txt must take precedence over benchmark metadata.'
    );

    echo "Benchmark smoke tests passed.\n";
} finally {
    foreach ($schedulerProcessesToStop as $schedulerProcess) {
        stopBenchmarkFixtureScheduler($schedulerProcess);
    }
    removeBenchmarkFixture($fixture);
    removeBenchmarkFixture($fixture . '-failure');
    removeBenchmarkFixture($fixture . '-scheduler-failure');
    removeBenchmarkFixture($fixture . '-initially-disabled');
    removeBenchmarkFixture($fixture . '-missing-customer-target');
    removeBenchmarkFixture($fixture . '-custom-repeats');
    removeBenchmarkFixture($fixture . '-missing-collector');
    removeBenchmarkFixture($fixture . '-module-failure');
    removeBenchmarkFixture($fixture . '-di-compile-failure');
    removeBenchmarkFixture($fixture . '-di-compile-rmdir-retry');
    removeBenchmarkFixture($fixture . '-di-compile-rmdir-persistent');
    removeBenchmarkFixture($fixture . '-interrupt');
    removeBenchmarkFixture($fixture . '-compile-interrupt');
    removeBenchmarkFixture($fixture . '-metadata-fallback');
}
