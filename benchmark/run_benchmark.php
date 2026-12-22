#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from CLI.\n");
    exit(1);
}

if (in_array('--help', $argv, true)
    || in_array('-h', $argv, true)
) {
    echo "Usage: php run_benchmark.php [--debug] [--worker-mode] [--repeats N] [--include-customer-targets]\n\n";
    echo "Run from a Magento root. PHP, system curl, Vegeta and existing target files are required.\n";
    echo "--repeats N sets the measurement rounds per phase and state (default: 10).\n";
    echo "--include-customer-targets opts in to targets_customer.txt (default: excluded).\n";
    echo "This script uses existing var/energetic/benchmark target files according to samples.txt;\n";
    echo "it never generates or modifies them. It toggles Energetic_M2Energetic and the optional\n";
    echo "Energetic_M2EnergeticCollector module, compiles DI after actual changes, and restores\n";
    echo "the original module states.\n";
    exit(0);
}

$benchmarkOptions = [
    'debug' => false,
    'worker_mode' => false,
    'include_customer_targets' => false,
    'repeats' => 10,
];
$repeatsProvided = false;
for ($argumentIndex = 1; $argumentIndex < count($argv); $argumentIndex++) {
    $argument = $argv[$argumentIndex];
    if ($argument === '--debug') {
        $benchmarkOptions['debug'] = true;
        continue;
    }
    if ($argument === '--worker-mode') {
        $benchmarkOptions['worker_mode'] = true;
        continue;
    }
    if ($argument === '--include-customer-targets') {
        $benchmarkOptions['include_customer_targets'] = true;
        continue;
    }
    if ($argument === '--repeats') {
        if ($repeatsProvided
            || !isset($argv[$argumentIndex + 1])
        ) {
            fwrite(STDERR, "--repeats requires one positive integer. Use --help for usage.\n");
            exit(2);
        }
        $value = $argv[++$argumentIndex];
        $repeatsProvided = true;
    } elseif (strpos($argument, '--repeats=') === 0) {
        if ($repeatsProvided) {
            fwrite(STDERR, "--repeats may only be specified once. Use --help for usage.\n");
            exit(2);
        }
        $value = substr($argument, strlen('--repeats='));
        $repeatsProvided = true;
    } else {
        fwrite(STDERR, "This script only accepts --debug, --worker-mode, --repeats and --include-customer-targets. Use --help for usage.\n");
        exit(2);
    }

    $repeats = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    if ($repeats === false) {
        fwrite(STDERR, "--repeats must be a positive integer. Use --help for usage.\n");
        exit(2);
    }
    $benchmarkOptions['repeats'] = $repeats;
}

final class EnergeticBenchmarkRunner
{
    private const FULL_ACTION_NAME = 'catalog_product_view';
    private const VEGETA_RATE = '1/2s';
    private const DEFAULT_BENCHMARK_REPEATS = 10;
    private const VEGETA_SINGLE_REQUEST_DURATION = '1s';
    private const VEGETA_TIMEOUT = '30s';
    private const VEGETA_REDIRECTS = 2;
    private const VEGETA_MAX_WORKERS = 1;
    private const SCHEDULER_LOCK_WAIT_SECONDS = 30;
    private const SCHEDULER_START_WAIT_SECONDS = 10;
    private const SCHEDULER_STOP_WAIT_SECONDS = 5;
    private const SCHEDULER_WAIT_STEP_MICROSECONDS = 100000;

    private $magentoRoot;
    private $benchmarkDirectory;
    private $lockHandle;
    private $schedulerCronLockHandle;
    private $recoveryMarker;
    private $temporaryDirectory;
    private $objectManager;
    private $schedulerPidFile;
    private $schedulerProcessLockFile;
    private $schedulerCronLockFile;
    private $schedulerWrapper;
    private $schedulerHost = '127.0.0.1';
    private $schedulerPort = 9456;
    private $schedulerListenPort = 9456;

    private $debug = false;
    private $waitAfterTrigger = false;
    private $workerMode = false;
    private $includeCustomerTargets = false;
    private $pendingSignal;
    private $recovering = false;
    private $progressBar;
    private $progressTotal = 0;
    private $progressCurrent = 0;
    private $progressActive = false;
    private $benchmarkRepeats = self::DEFAULT_BENCHMARK_REPEATS;

    private $homePageUrls = [];
    private $targetFiles = [];
    private $missingTargetGroups = [];
    private $samples = [];
    private $recoveryMarkerWritten = false;

    public function run(
        bool $debug = false,
        bool $workerMode = false,
        int $benchmarkRepeats = self::DEFAULT_BENCHMARK_REPEATS,
        bool $includeCustomerTargets = false
    ): void
    {
        $this->debug = $debug;
        $this->workerMode = $workerMode;
        $this->includeCustomerTargets = $includeCustomerTargets;
        if ($benchmarkRepeats < 1) {
            throw new RuntimeException('Benchmark repeats must be a positive integer.');
        }
        $this->benchmarkRepeats = $benchmarkRepeats;
        $this->magentoRoot = $this->findMagentoRoot();
        $this->benchmarkDirectory = $this->magentoRoot . '/var/energetic/benchmark';
        $this->recoveryMarker = $this->benchmarkDirectory . '/run_benchmark.recovery.json';
        if (!is_dir($this->benchmarkDirectory)
            || !is_writable($this->benchmarkDirectory)
        ) {
            throw new RuntimeException(
                'Benchmark directory is missing or not writable. Generate target files first.'
            );
        }
        if (!is_file($this->magentoRoot . '/bin/magento')
            || !is_readable($this->magentoRoot . '/bin/magento')
        ) {
            throw new RuntimeException('Magento CLI was not found at bin/magento.');
        }

        $this->acquireLock();
        register_shutdown_function([$this, 'recoverOnShutdown']);
        $failure = null;

        try {
            $this->installSignalHandlers();
            $this->assertNotInterrupted();
            $this->preflightExecutables();
            $this->initializeMagento();
            $this->initializeScheduler();
            $this->acquireSchedulerCronLock();
            if (is_file($this->recoveryMarker)) {
                $this->recoveryMarkerWritten = true;
                $this->recoverFromMarker();
            }
            $this->samples = $this->readSamples();
            $this->targetFiles = $this->validateTargetFiles();
            $this->homePageUrls = $this->readHomePageUrls();
            $initialState = [
                'module_enabled' => $this->readModuleEnabled(),
                'collector_module_enabled' => $this->readOptionalModuleEnabled(),
                'scheduler_running' => $this->isSchedulerRunning(),
            ];
            $this->temporaryDirectory = $this->createTemporaryDirectory();
            $this->snapshotTargetFiles();
            $initialState['temporary_directory'] = $this->temporaryDirectory;
            $this->writeRecoveryMarker($initialState);
            echo "For stable benchmark make sure testing machine is quiet (no high CPU tasks, no high I/O)\n";
            $this->initializeProgressBar();

            $coldStates = [false, true];
            $results = ['cold' => [], 'hot' => []];

            if ($this->samples['cold_requests']) {
                $this->reportMissingTargetGroups();
                foreach ($coldStates as $enabled) {
                    $this->assertNotInterrupted();
                    $state = $enabled ? 'enabled' : 'disabled';
                    $this->transitionBenchmarkState($enabled);
                    if ($this->debug) {
                        echo sprintf("\nCold benchmark with Energetic %s\n", $state);
                    }
                    $results['cold'][$state] = $this->runColdPhase($state);
                }
            }
            if ($this->samples['hot_requests']) {
                $this->reportMissingTargetGroups();
                foreach (array_reverse($coldStates) as $enabled) {
                    $this->assertNotInterrupted();
                    $state = $enabled ? 'enabled' : 'disabled';
                    $this->transitionBenchmarkState($enabled);
                    if ($this->debug) {
                        echo sprintf("\nHot benchmark with Energetic %s\n", $state);
                    }
                    $results['hot'][$state] = $this->runHotPhase($state);
                }
            }
            $this->assertNotInterrupted();
            $this->finishProgressBar();
            $this->printSummary($results);
        } catch (Throwable $exception) {
            $this->clearProgressBar();
            $failure = $exception;
        }

        try {
            if ($this->recoveryMarkerWritten
                && is_file($this->recoveryMarker)
            ) {
                $this->recoverFromMarker();
            }
        } catch (Throwable $exception) {
            if ($this->recoveryMarkerWritten
                && is_file($this->recoveryMarker)
            ) {
                $failure = new RuntimeException(
                    'Could not restore original module state. Recovery marker was retained. '
                    . $exception->getMessage(),
                    0,
                    $failure ?: $exception
                );
            } else {
                $failure = $exception;
            }
        }

        if ($this->recoveryMarkerWritten
            && !is_file($this->recoveryMarker)
        ) {
            $this->recoveryMarkerWritten = false;
        }

        if (!$this->recoveryMarkerWritten) {
            $this->removeTemporaryDirectory();
            $this->releaseLock();
            $this->releaseSchedulerCronLock();
        }
        if ($failure) {
            throw $failure;
        }
    }

    public function recoverOnShutdown(): void
    {
        if (!$this->recoveryMarkerWritten
            || !is_file($this->recoveryMarker)
        ) {
            return;
        }
        try {
            $this->recoverFromMarker();
            $this->releaseSchedulerCronLock();
        } catch (Throwable $exception) {
            fwrite(STDERR, "ERROR: Automatic module-state recovery failed; marker retained.\n");
        }
    }

    public function handleSignal(int $signal): void
    {
        $this->pendingSignal = $signal;
    }

    private function installSignalHandlers(): void
    {
        if (!function_exists('pcntl_signal')
            || !defined('SIGINT')
            || !defined('SIGTERM')
        ) {
            throw new RuntimeException('PHP pcntl is required for safe Ctrl+C module-state recovery.');
        }

        pcntl_signal(SIGINT, [$this, 'handleSignal']);
        pcntl_signal(SIGTERM, [$this, 'handleSignal']);
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
    }

    private function assertNotInterrupted(): void
    {
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
        if ($this->recovering
            || $this->pendingSignal === null
        ) {
            return;
        }

        $signalName = $this->pendingSignal === SIGINT ? 'SIGINT' : 'SIGTERM';
        throw new RuntimeException('Benchmark interrupted by ' . $signalName . '.');
    }

    private function preflightExecutables(): void
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (!function_exists('exec')
            || in_array('exec', $disabled, true)
        ) {
            throw new RuntimeException('PHP must allow exec() to run system curl and Vegeta.');
        }
        $this->executeCommand(['curl', '-q', '--version'], false, 'System curl is not installed or executable.');
        $this->executeCommand(
            ['vegeta', 'attack', '-help'],
            false,
            'Vegeta is not installed or executable.'
        );
        $this->executeCommand(
            ['vegeta', 'report', '-help'],
            false,
            'Vegeta report command is not available.'
        );
        $this->executeCommand(
            ['vegeta', 'encode', '-help'],
            false,
            'Vegeta per-request result encoding is not available.'
        );
    }

    private function findMagentoRoot(): string
    {
        $candidates = [getcwd() ?: null, getenv('MAGE_ROOT') ?: null, __DIR__];
        foreach ($candidates as $candidate) {
            if ($candidate === null
                || $candidate === ''
            ) {
                continue;
            }
            $directory = realpath($candidate) ?: $candidate;
            while ($directory !== dirname($directory)) {
                if (is_file($directory . '/app/bootstrap.php')) {
                    return $directory;
                }
                $directory = dirname($directory);
            }
            if (is_file($directory . '/app/bootstrap.php')) {
                return $directory;
            }
        }
        throw new RuntimeException('Could not locate Magento root. Run from Magento root or set MAGE_ROOT.');
    }

    private function acquireLock(): void
    {
        $this->lockHandle = fopen($this->benchmarkDirectory . '/run_benchmark.lock', 'c');
        if (false === $this->lockHandle
            || !flock($this->lockHandle, LOCK_EX | LOCK_NB)
        ) {
            throw new RuntimeException('Another run_benchmark.php process is already running.');
        }
    }

    private function releaseLock(): void
    {
        if (is_resource($this->lockHandle)) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }
    }

    private function initializeMagento(): void
    {
        require_once $this->magentoRoot . '/app/bootstrap.php';
        $bootstrap = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER);
        $this->objectManager = $bootstrap->getObjectManager();
        $deploymentConfig = $this->objectManager->get(\Magento\Framework\App\DeploymentConfig::class);
        $this->waitAfterTrigger = (bool) $deploymentConfig->get(
            'energetic/debug/wait_after_trigger',
            false
        );

        try {
            $this->objectManager->get(\Magento\Framework\App\State::class)->setAreaCode('frontend');
        } catch (\Magento\Framework\Exception\LocalizedException $exception) {
            // Frontend area is already set.
        }
    }

    private function initializeScheduler(): void
    {
        if (!function_exists('posix_kill')) {
            throw new RuntimeException('PHP POSIX is required to manage the Energetic scheduler safely.');
        }

        $deploymentConfig = $this->objectManager->get(\Magento\Framework\App\DeploymentConfig::class);
        $host = $deploymentConfig->get('energetic/trigger/host', '127.0.0.1');
        $port = $deploymentConfig->get('energetic/tcp/port', 9456);
        if (!is_string($host)
            || !preg_match('/^[A-Za-z0-9._:-]+$/', $host)
            || (!is_int($port) && !ctype_digit((string) $port))
            || (int) $port < 1
            || (int) $port > 65535
        ) {
            throw new RuntimeException('Magento energetic scheduler host or TCP port is invalid.');
        }

        $schedulerDirectory = $this->magentoRoot . '/var/energetic/scheduler';
        if (!is_dir($schedulerDirectory)
            && !mkdir($schedulerDirectory, 0775, true)
            && !is_dir($schedulerDirectory)
        ) {
            throw new RuntimeException('Could not create the Magento energetic scheduler directory.');
        }

        $this->schedulerHost = $host;
        $this->schedulerPort = (int) $port;
        $this->schedulerListenPort = $this->readSchedulerListenPort((int) $port);
        $this->schedulerPidFile = $schedulerDirectory . '/process.pid';
        $this->schedulerProcessLockFile = $schedulerDirectory . '/process.lock';
        $this->schedulerCronLockFile = $schedulerDirectory . '/cron.lock';
        $this->schedulerWrapper = $this->magentoRoot . '/vendor/energetic/m2-energetic/bin/m2energetic-scheduler';
        if (!is_file($this->schedulerWrapper)
            || !is_readable($this->schedulerWrapper)
        ) {
            throw new RuntimeException('Energetic scheduler wrapper is missing or unreadable.');
        }
    }

    private function acquireSchedulerCronLock(): void
    {
        $handle = fopen($this->schedulerCronLockFile, 'c');
        if (false === $handle) {
            throw new RuntimeException('Could not open Magento energetic scheduler cron lock.');
        }

        $maxIterations = (int) ceil(
            self::SCHEDULER_LOCK_WAIT_SECONDS * 1000000 / self::SCHEDULER_WAIT_STEP_MICROSECONDS
        );
        for ($attempt = 0; $attempt < $maxIterations; $attempt++) {
            $this->assertNotInterrupted();
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $this->schedulerCronLockHandle = $handle;
                return;
            }
            usleep(self::SCHEDULER_WAIT_STEP_MICROSECONDS);
        }

        fclose($handle);
        throw new RuntimeException('Timed out waiting for Magento energetic scheduler cron to finish.');
    }

    private function readSchedulerListenPort(int $fallbackPort): int
    {
        $listenAddress = getenv('M2ENERGETIC_SCHEDULER_TCP_LISTEN_ADDR') ?: null;
        $configPath = $this->magentoRoot . '/var/energetic/scheduler/config.toml';
        if ($listenAddress === null
            && is_readable($configPath)
        ) {
            $contents = file_get_contents($configPath);
            if (is_string($contents)
                && preg_match('/^\s*tcp_listen_addr\s*=\s*["\']([^"\']+)["\']\s*(?:#.*)?$/m', $contents, $matches)
            ) {
                $listenAddress = $matches[1];
            }
        }
        if ($listenAddress === null) {
            return $fallbackPort;
        }

        if (!preg_match('/^(?:\[[0-9A-Fa-f:]+\]|[^:]+):([0-9]{1,5})$/', $listenAddress, $matches)
            || (int) $matches[1] < 1
            || (int) $matches[1] > 65535
        ) {
            throw new RuntimeException('Energetic scheduler tcp_listen_addr is invalid.');
        }
        return (int) $matches[1];
    }

    private function releaseSchedulerCronLock(): void
    {
        if (is_resource($this->schedulerCronLockHandle)) {
            flock($this->schedulerCronLockHandle, LOCK_UN);
            fclose($this->schedulerCronLockHandle);
            $this->schedulerCronLockHandle = null;
        }
    }

    private function isLockHeld(string $path): bool
    {
        $handle = fopen($path, 'c');
        if (false === $handle) {
            throw new RuntimeException('Could not open scheduler lock file: ' . $path);
        }
        if (flock($handle, LOCK_EX | LOCK_NB)) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }
        fclose($handle);
        return true;
    }

    private function readSchedulerPid(): ?int
    {
        if (!is_readable($this->schedulerPidFile)) {
            return null;
        }
        $value = trim((string) file_get_contents($this->schedulerPidFile));
        if (!preg_match('/^[1-9][0-9]*$/', $value)) {
            return null;
        }
        return (int) $value;
    }

    private function isExpectedSchedulerProcess(int $pid): bool
    {
        if ($pid < 1 || !@posix_kill($pid, 0)) {
            return false;
        }

        if (PHP_OS === 'Linux') {
            $executable = @readlink('/proc/' . $pid . '/exe');
            $commandLine = @file_get_contents('/proc/' . $pid . '/cmdline');
            return (is_string($executable)
                    && strpos(basename($executable), 'm2energetic-scheduler') === 0)
                || (is_string($commandLine)
                    && strpos(str_replace("\0", ' ', $commandLine), 'm2energetic-scheduler') !== false);
        }

        if (PHP_OS === 'Darwin') {
            $output = [];
            $status = 0;
            exec('ps -p ' . $pid . ' -o command=', $output, $status);
            return $status === 0
                && strpos(implode(' ', $output), 'm2energetic-scheduler') !== false;
        }

        return false;
    }

    private function hasSchedulerListener(int $pid): bool
    {
        if (PHP_OS === 'Darwin') {
            $output = [];
            $status = 0;
            exec(
                'lsof -nP -a -p ' . $pid . ' -iTCP:' . $this->schedulerListenPort . ' -sTCP:LISTEN 2>/dev/null',
                $output,
                $status
            );
            return $status === 0 && count($output) > 1;
        }

        if (PHP_OS !== 'Linux') {
            return false;
        }

        $port = sprintf('%04X', $this->schedulerListenPort);
        $listeningInodes = [];
        foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $table) {
            if (!is_readable($table)) {
                continue;
            }
            foreach (file($table, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                $columns = preg_split('/\s+/', trim($line));
                if (isset($columns[1], $columns[3], $columns[9])
                    && substr($columns[1], -5) === ':' . $port
                    && $columns[3] === '0A'
                ) {
                    $listeningInodes[$columns[9]] = true;
                }
            }
        }
        if (!$listeningInodes) {
            return false;
        }

        foreach (glob('/proc/' . $pid . '/fd/*') ?: [] as $descriptor) {
            $socket = @readlink($descriptor);
            if (is_string($socket)
                && preg_match('/^socket:\[(\d+)\]$/', $socket, $matches)
                && isset($listeningInodes[$matches[1]])
            ) {
                return true;
            }
        }
        return false;
    }

    private function isSchedulerTcpReachable(): bool
    {
        $host = $this->schedulerHost;
        if (strpos($host, ':') !== false
            && $host[0] !== '['
        ) {
            $host = '[' . $host . ']';
        }
        $socket = @stream_socket_client(
            'tcp://' . $host . ':' . $this->schedulerPort,
            $errorCode,
            $errorMessage,
            1
        );
        if (false === $socket) {
            return false;
        }
        fclose($socket);
        return true;
    }

    private function isSchedulerReady(int $pid): bool
    {
        return $this->isExpectedSchedulerProcess($pid)
            && $this->isLockHeld($this->schedulerProcessLockFile)
            && $this->hasSchedulerListener($pid)
            && $this->isSchedulerTcpReachable();
    }

    private function isSchedulerRunning(): bool
    {
        if (!$this->isLockHeld($this->schedulerProcessLockFile)) {
            return false;
        }
        $pid = $this->readSchedulerPid();
        if ($pid === null
            || !$this->isExpectedSchedulerProcess($pid)
        ) {
            throw new RuntimeException('Scheduler process lock is held, but its PID is missing or invalid.');
        }
        if (!$this->isSchedulerReady($pid)) {
            throw new RuntimeException('Energetic scheduler is running but failed its initial readiness check.');
        }
        return true;
    }

    private function waitForSchedulerReady(): void
    {
        $maxIterations = (int) ceil(
            self::SCHEDULER_START_WAIT_SECONDS * 1000000 / self::SCHEDULER_WAIT_STEP_MICROSECONDS
        );
        for ($attempt = 0; $attempt < $maxIterations; $attempt++) {
            $this->assertNotInterrupted();
            $pid = $this->readSchedulerPid();
            if ($pid !== null && $this->isSchedulerReady($pid)) {
                if ($this->debug) {
                    echo sprintf("Energetic scheduler is ready (PID %d).\n", $pid);
                }
                return;
            }
            usleep(self::SCHEDULER_WAIT_STEP_MICROSECONDS);
        }
        throw new RuntimeException('Energetic scheduler did not become ready before benchmark requests.');
    }

    private function startScheduler(): void
    {
        $maxIterations = (int) ceil(
            self::SCHEDULER_START_WAIT_SECONDS * 1000000 / self::SCHEDULER_WAIT_STEP_MICROSECONDS
        );
        for ($attempt = 0; $attempt < $maxIterations; $attempt++) {
            $this->assertNotInterrupted();
            if ($this->isLockHeld($this->schedulerProcessLockFile)) {
                $pid = $this->readSchedulerPid();
                if ($pid !== null
                    && $this->isExpectedSchedulerProcess($pid)
                    && $this->isSchedulerReady($pid)
                ) {
                    return;
                }
                usleep(self::SCHEDULER_WAIT_STEP_MICROSECONDS);
                continue;
            }

            $pid = $this->readSchedulerPid();
            if ($pid !== null
                && $this->isExpectedSchedulerProcess($pid)
            ) {
                throw new RuntimeException('Energetic scheduler PID is alive without holding its process lock.');
            }
            if (is_file($this->schedulerPidFile)) {
                unlink($this->schedulerPidFile);
            }

            $originalDirectory = getcwd();
            if (!chdir($this->magentoRoot)) {
                throw new RuntimeException('Could not change to Magento root to start the scheduler.');
            }
            try {
                $this->executeCommand(
                    [PHP_BINARY, $this->schedulerWrapper],
                    false,
                    'Could not start the Energetic scheduler.',
                    true,
                    'Scheduler startup'
                );
            } finally {
                if (is_string($originalDirectory)) {
                    chdir($originalDirectory);
                }
            }
            $this->waitForSchedulerReady();
            return;
        }
        throw new RuntimeException('Energetic scheduler did not become ready before benchmark requests.');
    }

    private function stopScheduler(): void
    {
        $lockHeld = $this->isLockHeld($this->schedulerProcessLockFile);
        $pid = $this->readSchedulerPid();
        if (!$lockHeld) {
            if ($pid !== null
                && $this->isExpectedSchedulerProcess($pid)
            ) {
                throw new RuntimeException('Energetic scheduler PID is alive without holding its process lock.');
            }
            if (is_file($this->schedulerPidFile)) {
                unlink($this->schedulerPidFile);
            }
            return;
        }
        if ($pid === null || !$this->isExpectedSchedulerProcess($pid)) {
            throw new RuntimeException('Scheduler process lock is held, but its PID is missing or invalid.');
        }

        if (!@posix_kill($pid, SIGTERM)) {
            throw new RuntimeException('Could not send SIGTERM to the verified Energetic scheduler process.');
        }

        $maxIterations = (int) ceil(
            self::SCHEDULER_STOP_WAIT_SECONDS * 1000000 / self::SCHEDULER_WAIT_STEP_MICROSECONDS
        );
        for ($attempt = 0; $attempt < $maxIterations; $attempt++) {
            $this->assertNotInterrupted();
            if (!$this->isLockHeld($this->schedulerProcessLockFile)) {
                $this->deleteSchedulerPid($pid);
                if ($this->debug) {
                    echo sprintf("Energetic scheduler stopped (PID %d).\n", $pid);
                }
                return;
            }
            usleep(self::SCHEDULER_WAIT_STEP_MICROSECONDS);
        }

        if ($this->isLockHeld($this->schedulerProcessLockFile)
            && $this->isExpectedSchedulerProcess($pid)
        ) {
            @posix_kill($pid, SIGKILL);
        }
        for ($attempt = 0; $attempt < $maxIterations; $attempt++) {
            $this->assertNotInterrupted();
            if (!$this->isLockHeld($this->schedulerProcessLockFile)) {
                $this->deleteSchedulerPid($pid);
                return;
            }
            usleep(self::SCHEDULER_WAIT_STEP_MICROSECONDS);
        }
        throw new RuntimeException('Energetic scheduler did not stop and release its process lock.');
    }

    private function deleteSchedulerPid(int $pid): void
    {
        if ($this->readSchedulerPid() === $pid
            && is_file($this->schedulerPidFile)
        ) {
            unlink($this->schedulerPidFile);
        }
    }

    private function transitionBenchmarkState(bool $enabled): void
    {
        if (!$enabled) {
            $this->stopScheduler();
            if ($this->isLockHeld($this->schedulerProcessLockFile)) {
                throw new RuntimeException('Energetic scheduler process lock is still held before disabled benchmark phase.');
            }
            $this->setModuleEnabled(false);
            return;
        }

        $this->setModuleEnabled(true);
        $this->startScheduler();
    }

    private function readSamples(): array
    {
        $directory = $this->magentoRoot . '/var/energetic/samples';
        $paths = [
            $directory . '/' . self::FULL_ACTION_NAME . '/samples.txt',
            $directory . '/hyva/' . self::FULL_ACTION_NAME . '/samples.txt',
        ];
        $samplesPath = null;
        foreach ($paths as $path) {
            if (is_file($path)) {
                $samplesPath = $path;
                break;
            }
        }
        if (null === $samplesPath) {
            return $this->readBenchmarkMetadata();
        }
        if (!is_readable($samplesPath)) {
            throw new RuntimeException('catalog_product_view samples.txt exists but is not readable.');
        }

        $samples = ['guest' => false, 'customer' => false, 'cold_requests' => true, 'hot_requests' => true];
        $found = [];
        foreach (file($samplesPath, FILE_IGNORE_NEW_LINES) as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) {
                continue;
            }
            $key = trim(substr($line, 0, $separator));
            if (!array_key_exists($key, $samples)) {
                continue;
            }
            $value = strtolower(trim(substr($line, $separator + 1)));
            if ($value !== 'yes'
                && $value !== 'no'
            ) {
                throw new RuntimeException('samples.txt has invalid value for ' . $key . '.');
            }
            $samples[$key] = $value === 'yes';
            $found[$key] = true;
        }
        if (!isset($found['guest'])
            || !isset($found['customer'])
        ) {
            throw new RuntimeException('samples.txt must define guest and customer flags.');
        }
        if (!$samples['guest']
            && !$this->includeCustomerTargets
        ) {
            throw new RuntimeException('No guest targets are enabled and customer targets were not requested.');
        }
        if (!$samples['cold_requests']
            && !$samples['hot_requests']
        ) {
            throw new RuntimeException('samples.txt enables neither cold nor hot requests.');
        }
        return $samples;
    }

    private function readBenchmarkMetadata(): array
    {
        $metadataPath = $this->benchmarkDirectory . '/metadata.txt';
        if (!is_file($metadataPath)
            || !is_readable($metadataPath)
        ) {
            throw new RuntimeException(
                'Readable catalog_product_view samples.txt or benchmark metadata.txt not found. '
                . 'Collect samples or generate benchmark targets first.'
            );
        }

        $metadata = [
            'guest' => false,
            'customer' => false,
            'cold_requests' => false,
            'hot_requests' => false,
        ];
        $found = [];
        $contents = file($metadataPath, FILE_IGNORE_NEW_LINES);
        if (false === $contents) {
            throw new RuntimeException('Could not read benchmark metadata.');
        }

        foreach ($contents as $line) {
            $separator = strpos($line, ':');
            if (false === $separator) {
                continue;
            }

            $key = trim(substr($line, 0, $separator));
            if (!array_key_exists($key, $metadata)) {
                continue;
            }

            $value = strtolower(trim(substr($line, $separator + 1)));
            if ('yes' !== $value
                && 'no' !== $value
            ) {
                throw new RuntimeException('Benchmark metadata has invalid value for ' . $key . '.');
            }

            $metadata[$key] = 'yes' === $value;
            $found[$key] = true;
        }

        foreach (array_keys($metadata) as $key) {
            if (!isset($found[$key])) {
                throw new RuntimeException('Benchmark metadata must define ' . $key . '.');
            }
        }
        if (!$metadata['cold_requests']
            && !$metadata['hot_requests']
        ) {
            throw new RuntimeException('Benchmark metadata enables neither cold nor hot requests.');
        }
        if (!$metadata['guest']
            && !$this->includeCustomerTargets
        ) {
            throw new RuntimeException('No guest targets are enabled and customer targets were not requested.');
        }
        if ($metadata['customer']
            && !$this->includeCustomerTargets
            && !$metadata['guest']
        ) {
            throw new RuntimeException('Customer-only benchmark metadata requires --include-customer-targets.');
        }

        return $metadata;
    }

    private function validateTargetFiles(): array
    {
        $targets = [];
        foreach (['guest', 'customer'] as $group) {
            $includeGroup = $group === 'customer'
                ? $this->includeCustomerTargets
                : ($this->samples['guest'] ?? true);
            if (!$includeGroup) {
                continue;
            }
            $path = $this->benchmarkDirectory . '/targets_' . $group . '.txt';
            if (!is_file($path)
                && $group === 'customer'
            ) {
                $this->missingTargetGroups[] = $group;
                continue;
            }
            if (!is_file($path)
                || !is_readable($path)
            ) {
                throw new RuntimeException('Missing or unreadable target file ' . basename($path) . '. Generate it separately.');
            }
            $content = file_get_contents($path);
            if ($content === false
                || trim($content) === ''
            ) {
                throw new RuntimeException('Target file is empty: ' . basename($path));
            }
            $blocks = preg_split('/(?:\r?\n){2,}/', trim($content));
            $count = 0;
            $urls = [];
            foreach ($blocks as $block) {
                $lines = preg_split('/\r\n|\r|\n/', trim($block));
                if (!$lines || !preg_match(
                    '/^(GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\s+(https?:\/\/\S+)(?:\s+HTTP\/1\.[01])?$/i',
                    trim($lines[0]),
                    $targetParts
                )) {
                    throw new RuntimeException('Invalid target block in ' . basename($path) . '.');
                }
                foreach (array_slice($lines, 1) as $header) {
                    if (!preg_match('/^[A-Za-z0-9-]+:\s*.*$/', $header)) {
                        throw new RuntimeException('Invalid target header in ' . basename($path) . '.');
                    }
                }
                $headers = array_slice($lines, 1);
                $urls[] = [
                    'method' => strtoupper($targetParts[1]),
                    'url' => $targetParts[2],
                    'headers' => $headers,
                ];
                $count++;
            }
            if ($count === 0) {
                throw new RuntimeException('No targets found in ' . basename($path) . '.');
            }
            $targets[] = ['path' => $path, 'count' => $count, 'urls' => array_values($urls)];
        }
        if (!$targets) {
            throw new RuntimeException('No readable target files are available for the enabled benchmark groups.');
        }
        return $targets;
    }

    private function reportMissingTargetGroups(): void
    {
        foreach ($this->missingTargetGroups as $group) {
            echo 'Skipping ' . $group . ' benchmarks: targets_' . $group . '.txt is missing.' . PHP_EOL;
        }
        $this->missingTargetGroups = [];
    }

    private function readHomePageUrls(): array
    {
        $targetHosts = [];
        foreach ($this->targetFiles as $targetFile) {
            foreach ($targetFile['urls'] as $target) {
                $host = parse_url($target['url'], PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $targetHosts[strtolower($host)] = true;
                }
            }
        }

        $manager = $this->objectManager->get(\Magento\Store\Model\StoreManagerInterface::class);
        $urls = [];
        foreach ($manager->getStores() as $store) {
            if ((int) $store->getId() <= 0) {
                continue;
            }

            $secure = $store->isUrlSecure();
            $url = (string) $store->getBaseUrl(
                \Magento\Framework\UrlInterface::URL_TYPE_LINK,
                $secure
            );
            if (!preg_match('/^https?:\/\//i', $url)) {
                throw new RuntimeException('Magento returned an invalid home-page URL.');
            }

            $storeHost = parse_url($url, PHP_URL_HOST);
            if (is_string($storeHost)
                && isset($targetHosts[strtolower($storeHost)])
            ) {
                $urls[] = $url;
            }
        }
        if (!$urls) {
            throw new RuntimeException('No Magento store home pages match the hosts in the benchmark target files.');
        }

        return array_values(array_unique($urls));
    }

    private function readModuleEnabled(): bool
    {
        $enabled = $this->readOptionalModuleEnabled('Energetic_M2Energetic');
        if ($enabled === null) {
            throw new RuntimeException('Energetic_M2Energetic module does not exist.');
        }

        return $enabled;
    }

    private function readOptionalModuleEnabled(string $moduleName = 'Energetic_M2EnergeticCollector'): ?bool
    {
        $output = $this->executeCommand(
            [PHP_BINARY, $this->magentoRoot . '/bin/magento', 'module:status', $moduleName, '--no-ansi'],
            true,
            'Could not read ' . $moduleName . ' module status.'
        );
        $statusLines = array_values(array_filter(array_map('trim', $output)));
        foreach ($statusLines as $statusLine) {
            if (preg_match('/^' . preg_quote($moduleName, '/') . '\s*:\s*Module is enabled$/', $statusLine)) {
                return true;
            }
            if (preg_match('/^' . preg_quote($moduleName, '/') . '\s*:\s*Module is disabled$/', $statusLine)) {
                return false;
            }
            if (preg_match('/^' . preg_quote($moduleName, '/') . '\s*:\s*Module does not exist$/', $statusLine)) {
                return null;
            }
        }
        throw new RuntimeException('Magento returned an unexpected ' . $moduleName . ' module status.');
    }

    private function setModuleEnabled(bool $enabled): void
    {
        $this->setModuleStates($enabled, $enabled);
    }

    private function setModuleStates(bool $requiredEnabled, ?bool $collectorEnabled): void
    {
        $changed = false;
        if ($collectorEnabled === true) {
            $changed = $this->setRequiredModuleEnabled($requiredEnabled) || $changed;
            $changed = $this->setOptionalModuleEnabled(true) || $changed;
        } else {
            if ($collectorEnabled !== null) {
                $changed = $this->setOptionalModuleEnabled($collectorEnabled) || $changed;
            }
            $changed = $this->setRequiredModuleEnabled($requiredEnabled) || $changed;
        }

        if (!$changed) {
            return;
        }

        $this->executeCommand(
            [PHP_BINARY, $this->magentoRoot . '/bin/magento', 'setup:di:compile'],
            false,
            'Magento setup:di:compile failed after the module-state transition.',
            true,
            'Magento',
            true
        );
        if ($this->workerMode) {
            $this->promptForWorkerRestart();
        }
    }

    private function setRequiredModuleEnabled(bool $enabled): bool
    {
        $action = $enabled ? 'module:enable' : 'module:disable';
        if ($this->readModuleEnabled() === $enabled) {
            return false;
        }

        $changed = $this->executeCommandAllowNoModuleChanges(
            [PHP_BINARY, $this->magentoRoot . '/bin/magento', $action, 'Energetic_M2Energetic'],
            'Could not run Magento ' . $action . ' for Energetic_M2Energetic.'
        );
        if ($this->readModuleEnabled() !== $enabled) {
            throw new RuntimeException('Magento module status does not match the requested state.');
        }

        return $changed;
    }

    private function setOptionalModuleEnabled(bool $enabled): bool
    {
        $currentState = $this->readOptionalModuleEnabled();
        if ($currentState === $enabled) {
            return false;
        }

        $action = $enabled ? 'module:enable' : 'module:disable';
        $this->executeCommandIgnoringResultCode(
            [PHP_BINARY, $this->magentoRoot . '/bin/magento', $action, 'Energetic_M2EnergeticCollector']
        );

        if ($currentState === null) {
            return false;
        }

        $newState = $this->readOptionalModuleEnabled();
        if ($newState === null
            || $newState !== $enabled
        ) {
            throw new RuntimeException('Energetic_M2EnergeticCollector module status does not match the requested state.');
        }

        return true;
    }

    private function executeCommandIgnoringResultCode(array $arguments): void
    {
        $shellCommand = implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        $output = [];
        $status = 0;
        if ($this->debug) {
            echo sprintf("Executing %s\n", $shellCommand);
        }
        exec($shellCommand, $output, $status);
        $this->assertNotInterrupted();
        if ($this->debug) {
            echo sprintf("Finished %s\n", $shellCommand);
        }
    }

    private function initializeProgressBar(): void
    {
        if ($this->debug) {
            return;
        }

        $phaseTicks = 0;
        if ($this->samples['cold_requests']) {
            $phaseTicks += $this->benchmarkRepeats * 2;
        }
        if ($this->samples['hot_requests']) {
            $phaseTicks += ($this->benchmarkRepeats + 1) * 2;
        }
        $this->progressTotal = count($this->targetFiles) * $phaseTicks;
        if ($this->progressTotal === 0) {
            return;
        }
        $this->progressActive = true;

        $progressBarClass = \Symfony\Component\Console\Helper\ProgressBar::class;
        $consoleOutputClass = \Symfony\Component\Console\Output\ConsoleOutput::class;
        if (class_exists($progressBarClass)
            && class_exists($consoleOutputClass)
            && $this->hasPublicProgressBarMethods($progressBarClass)
        ) {
            $output = new $consoleOutputClass();
            $this->progressBar = new $progressBarClass($output);
            $this->progressBar->setFormat('%current%/%max% [%bar%] %percent:3s%%');
            $this->progressBar->start($this->progressTotal);
            return;
        }

        $this->displayFallbackProgress();
    }

    private function hasPublicProgressBarMethods(string $progressBarClass): bool
    {
        foreach (['setFormat', 'start', 'advance', 'finish', 'clear', 'display'] as $methodName) {
            if (!method_exists($progressBarClass, $methodName)) {
                return false;
            }
            $method = new ReflectionMethod($progressBarClass, $methodName);
            if (!$method->isPublic()) {
                return false;
            }
        }

        return true;
    }

    private function advanceProgressBar(): void
    {
        if ($this->progressTotal === 0) {
            return;
        }

        $this->progressCurrent++;
        if ($this->progressBar !== null) {
            $this->progressBar->advance();
            return;
        }

        $this->displayFallbackProgress();
    }

    private function displayFallbackProgress(): void
    {
        fwrite(
            STDERR,
            sprintf("\rBenchmark progress %d/%d", $this->progressCurrent, $this->progressTotal)
        );
    }

    private function finishProgressBar(): void
    {
        $this->progressActive = false;
        if ($this->progressBar !== null) {
            $this->progressBar->finish();
            $this->progressBar = null;
            return;
        }

        if ($this->progressTotal > 0) {
            fwrite(STDERR, PHP_EOL);
        }
    }

    private function clearProgressBar(): void
    {
        $this->progressActive = false;
        if ($this->progressBar !== null) {
            $this->progressBar->clear();
            fwrite(STDERR, PHP_EOL);
            $this->progressBar = null;
            return;
        }

        if ($this->progressTotal > 0) {
            fwrite(STDERR, PHP_EOL);
        }
    }

    private function promptForWorkerRestart(): void
    {
        $hasProgress = $this->progressActive;
        if ($hasProgress) {
            if ($this->progressBar !== null) {
                $this->progressBar->clear();
            }
            fwrite(STDERR, PHP_EOL);
        }

        echo "Now restart your worker mode application (e.g. FrankenPHP container) and press Enter\n";
        fgets(STDIN);

        if (!$hasProgress) {
            return;
        }
        if ($this->progressBar !== null) {
            $this->progressBar->display();
            return;
        }

        $this->displayFallbackProgress();
    }

    private function executeCommandAllowNoModuleChanges(array $arguments, string $error): bool
    {
        $shellCommand = implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        $output = [];
        $status = 0;
        if ($this->debug) {
            echo sprintf("Executing %s\n", $shellCommand);
        }
        exec($shellCommand, $output, $status);
        $this->assertNotInterrupted();
        if ($this->debug) {
            echo sprintf("Finished %s\n", $shellCommand);
        }
        if ($status === 0) {
            return true;
        }
        if ($status === 1
            && in_array('No modules were changed.', array_map('trim', $output), true)
        ) {
            return false;
        }

        $commandOutput = trim(implode(PHP_EOL, $output));
        $error .= sprintf(' Command exit code: %d.', $status);
        if ($commandOutput !== '') {
            $error .= ' Command output: ' . substr($commandOutput, 0, 4000);
        }
        throw new RuntimeException($error);
    }

    private function createTemporaryDirectory(): string
    {
        $path = $this->benchmarkDirectory . '/run_' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0700)) {
            throw new RuntimeException('Could not create private benchmark working directory.');
        }
        return $path;
    }

    private function snapshotTargetFiles(): void
    {
        $singleTargetFiles = [];
        foreach ($this->targetFiles as $index => $target) {
            foreach ($target['urls'] as $urlIndex => $url) {
                $path = sprintf(
                    '%s/target_%d_%d.txt',
                    $this->temporaryDirectory,
                    $index,
                    $urlIndex
                );
                $lines = [$url['method'] . ' ' . $url['url']];
                $lines = array_merge($lines, $url['headers']);
                if (file_put_contents($path, implode("\n", $lines) . "\n") === false
                    || !chmod($path, 0600)
                ) {
                    @unlink($path);
                    throw new RuntimeException('Could not create a private snapshot of a target.');
                }
                $singleTargetFiles[] = [
                    'path' => $path,
                    'count' => 1,
                    'urls' => [$url],
                ];
            }
        }
        $this->targetFiles = $singleTargetFiles;
    }

    private function writeRecoveryMarker(array $state): void
    {
        $json = json_encode($state);
        if ($json === false) {
            throw new RuntimeException('Could not encode recovery marker.');
        }
        $temp = $this->recoveryMarker . '.' . getmypid() . '.tmp';
        if (file_put_contents($temp, $json, LOCK_EX) === false
            || !chmod($temp, 0600)
        ) {
            @unlink($temp);
            throw new RuntimeException('Could not write protected recovery marker.');
        }
        if (!rename($temp, $this->recoveryMarker)) {
            @unlink($temp);
            throw new RuntimeException('Could not install recovery marker.');
        }
        $this->recoveryMarkerWritten = true;
    }

    private function recoverFromMarker(): void
    {
        $this->recovering = true;
        try {
            $json = file_get_contents($this->recoveryMarker);
            $state = $json === false ? null : json_decode($json, true);
            if (!is_array($state)
                || !array_key_exists('module_enabled', $state)
                || !is_bool($state['module_enabled'])
                || (array_key_exists('collector_module_enabled', $state)
                    && $state['collector_module_enabled'] !== null
                    && !is_bool($state['collector_module_enabled']))
                || (array_key_exists('scheduler_running', $state)
                    && !is_bool($state['scheduler_running']))
            ) {
                throw new RuntimeException('Invalid recovery marker; manual module-state recovery is required.');
            }

            if ($this->pendingSignal === SIGINT) {
                fwrite(STDOUT, "Aborted via Ctrl+C\n");
                fwrite(STDOUT, "Restoring modules states\n");
            }

            $schedulerShouldRun = array_key_exists('scheduler_running', $state)
                ? $state['scheduler_running']
                : $state['module_enabled'];
            $this->stopScheduler();
            $this->setModuleStates(
                $state['module_enabled'],
                $state['collector_module_enabled']
            );
            if ($schedulerShouldRun) {
                $this->startScheduler();
            }

            if (isset($state['temporary_directory'])) {
                $temp = $state['temporary_directory'];
                if (realpath(dirname($temp)) !== realpath($this->benchmarkDirectory)
                    || !preg_match('/^run_[a-f0-9]{16}$/', basename($temp))
                ) {
                    throw new RuntimeException('Recovery marker has an invalid temporary directory.');
                }
                $this->removeDirectoryRecursively($temp);
            }
            if (!unlink($this->recoveryMarker)) {
                throw new RuntimeException('Restored module state but could not remove recovery marker.');
            }
            $this->recoveryMarkerWritten = false;
        } finally {
            $this->recovering = false;
        }
    }


    private function runColdPhase(string $state): array
    {
        $attackFiles = [];
        for ($round = 1; $round <= $this->benchmarkRepeats; $round++) {
            foreach ($this->targetFiles as $index => $target) {
                $this->assertNotInterrupted();
                $this->flushMagentoCache();
                $this->prewarmHomePages();
                $attackPath = $this->attackPath('cold', $state, $round, $index);
                $this->runVegetaAttack(
                    $target,
                    $attackPath,
                    sprintf(
                        'cold-%s-r%d-t%d',
                        $state,
                        $round,
                        $index
                    )
                );
                $this->advanceProgressBar();
                $attackFiles[] = $attackPath;
            }
        }

        return $this->summarizeAttackRounds($attackFiles, 'cold', $state);
    }

    private function runHotPhase(string $state): array
    {
        $this->assertNotInterrupted();
        $this->prewarmHomePages();
        foreach ($this->targetFiles as $index => $target) {
            $this->assertNotInterrupted();
            $warmPath = $this->temporaryDirectory . '/warm_' . $state . '_' . $index . '.bin';
            $this->runVegetaAttack(
                $target,
                $warmPath,
                'warm-' . $state . '-t' . $index
            );
            $this->advanceProgressBar();
        }

        $attackFiles = [];
        for ($round = 1; $round <= $this->benchmarkRepeats; $round++) {
            foreach ($this->targetFiles as $index => $target) {
                $this->assertNotInterrupted();
                $attackPath = $this->attackPath('hot', $state, $round, $index);
                $this->runVegetaAttack(
                    $target,
                    $attackPath,
                    sprintf(
                        'hot-%s-r%d-t%d',
                        $state,
                        $round,
                        $index
                    )
                );
                $this->advanceProgressBar();
                $attackFiles[] = $attackPath;
            }
        }

        return $this->summarizeAttackRounds($attackFiles, 'hot', $state);
    }

    private function attackPath(string $phase, string $state, int $round, int $targetIndex): string
    {
        return sprintf(
            '%s/%s_%s_r%d_target_%d.bin',
            $this->temporaryDirectory,
            $phase,
            $state,
            $round,
            $targetIndex
        );
    }

    private function flushMagentoCache(): void
    {
        $this->executeCommand(
            [PHP_BINARY, $this->magentoRoot . '/bin/magento', 'cache:flush'],
            false,
            'Magento cache:flush failed during cold benchmark.'
        );
    }

    private function summarizeAttackRounds(array $attackFiles, string $expectedPhase, string $expectedState): array
    {
        $encodedPath = $this->temporaryDirectory . '/encoded-results-' . bin2hex(random_bytes(8)) . '.jsonl';
        $command = array_merge(['vegeta', 'encode', '-to=json'], $attackFiles);
        $shellCommand = implode(' ', array_map('escapeshellarg', $command))
            . ' > ' . escapeshellarg($encodedPath)
            . ' 2>/dev/null';
        $commandOutput = [];
        $commandStatus = 0;
        exec($shellCommand, $commandOutput, $commandStatus);
        if ($commandStatus !== 0
            || !is_file($encodedPath)
            || filesize($encodedPath) === 0
        ) {
            @unlink($encodedPath);
            throw new RuntimeException('Vegeta could not decode per-request attack results.');
        }

        $encodedHandle = fopen($encodedPath, 'rb');
        if (false === $encodedHandle) {
            @unlink($encodedPath);
            throw new RuntimeException('Could not read decoded Vegeta request results.');
        }

        $observations = [];
        $roundTargetCounts = [];
        try {
            while (($line = fgets($encodedHandle)) !== false) {
                $row = json_decode($line, true);
                if (!is_array($row)
                    || !isset($row['method'], $row['url'], $row['latency'], $row['code'], $row['attack'], $row['seq'])
                    || !is_string($row['method'])
                    || !is_string($row['url'])
                    || !is_numeric($row['latency'])
                    || !is_numeric($row['code'])
                    || !is_numeric($row['seq'])
                    || !is_string($row['attack'])
                ) {
                    throw new RuntimeException('Vegeta returned an invalid per-request JSON result.');
                }
                if (!preg_match('/^(cold|hot)-(enabled|disabled)-r(\d+)-t(\d+)$/', $row['attack'], $attackParts)
                    || $attackParts[1] !== $expectedPhase
                    || $attackParts[2] !== $expectedState
                ) {
                    throw new RuntimeException('Vegeta result is missing its benchmark round and target identity.');
                }
                $round = (int) $attackParts[3];
                $targetIndex = (int) $attackParts[4];
                if ($round < 1
                    || $round > $this->benchmarkRepeats
                    || !isset($this->targetFiles[$targetIndex])
                ) {
                    throw new RuntimeException('Vegeta result has an out-of-range round or target index.');
                }
                $roundTargetCounts[$round][$targetIndex] = ($roundTargetCounts[$round][$targetIndex] ?? 0) + 1;

                $key = $targetIndex . ':' . (int) $row['seq'];
                $sequence = (int) $row['seq'];
                $expectedTargetCount = $this->targetFiles[$targetIndex]['count'];
                if ($sequence < 0
                    || $sequence >= $expectedTargetCount
                ) {
                    throw new RuntimeException('Vegeta result sequence exceeds the target-file count.');
                }
                $expectedTarget = $this->targetFiles[$targetIndex]['urls'][$sequence];
                if (strtoupper($row['method']) !== $expectedTarget['method']
                    || $row['url'] !== $expectedTarget['url']
                ) {
                    throw new RuntimeException('Vegeta results do not match the private target snapshot.');
                }
                if (!isset($observations[$key])) {
                    $observations[$key] = [
                        'method' => null,
                        'url' => null,
                        'rounds' => [],
                        'samples' => 0,
                        'failed' => 0,
                        'best_latency_ns' => null,
                        'best_adjusted_latency_ns' => null,
                    ];
                }
                if (isset($observations[$key]['rounds'][$round])) {
                    throw new RuntimeException('Vegeta produced duplicate samples for one target in a round.');
                }
                $observations[$key]['rounds'][$round] = true;
                $observations[$key]['samples']++;
                if ($observations[$key]['method'] === null) {
                    $observations[$key]['method'] = $row['method'];
                    $observations[$key]['url'] = $row['url'];
                } elseif ($observations[$key]['method'] !== $row['method']
                    || $observations[$key]['url'] !== $row['url']
                ) {
                    throw new RuntimeException('A target changed method or URL across benchmark rounds.');
                }

                $isSuccess = (int) $row['code'] >= 200
                    && (int) $row['code'] < 300
                    && empty($row['error']);
                if (!$isSuccess) {
                    $observations[$key]['failed']++;
                    continue;
                }
                $latency = (int) $row['latency'];
                if ($observations[$key]['best_latency_ns'] === null
                    || $latency < $observations[$key]['best_latency_ns']
                ) {
                    $observations[$key]['best_latency_ns'] = $latency;
                    $observations[$key]['best_adjusted_latency_ns'] = $this->adjustLatency(
                        $latency,
                        $expectedState
                    );
                }
            }
        } finally {
            fclose($encodedHandle);
            @unlink($encodedPath);
        }

        $totalTargets = array_sum(array_column($this->targetFiles, 'count'));
        if (count($observations) !== $totalTargets) {
            throw new RuntimeException('Vegeta results do not contain every product target.');
        }
        $expectedTargetIndexes = array_keys($this->targetFiles);
        for ($round = 1; $round <= $this->benchmarkRepeats; $round++) {
            if (!isset($roundTargetCounts[$round])) {
                throw new RuntimeException('Vegeta produced incomplete target coverage for a benchmark round.');
            }
            $actualTargetIndexes = array_keys($roundTargetCounts[$round]);
            sort($actualTargetIndexes);
            if ($actualTargetIndexes !== $expectedTargetIndexes) {
                throw new RuntimeException('Vegeta produced incomplete target coverage for a benchmark round.');
            }
            foreach ($roundTargetCounts[$round] as $targetIndex => $count) {
                if ($count !== $this->targetFiles[$targetIndex]['count']) {
                    throw new RuntimeException('A benchmark round did not include each target exactly once.');
                }
            }
        }

        $bestLatencyTotal = 0;
        $bestAdjustedLatencyTotal = 0;
        $successfulTargets = 0;
        $totalSamples = 0;
        $failedSamples = 0;
        foreach ($observations as $observation) {
            if (count($observation['rounds']) !== $this->benchmarkRepeats) {
                throw new RuntimeException('A target does not have exactly the configured repeat count.');
            }
            $totalSamples += $observation['samples'];
            $failedSamples += $observation['failed'];
            if ($observation['best_latency_ns'] === null) {
                continue;
            }
            $bestLatencyTotal += $observation['best_latency_ns'];
            $bestAdjustedLatencyTotal += $observation['best_adjusted_latency_ns'];
            $successfulTargets++;
        }
        if ($successfulTargets === 0) {
            throw new RuntimeException('No target had a successful Vegeta response.');
        }
        if ($successfulTargets !== $totalTargets) {
            throw new RuntimeException(
                'At least one target had no successful response in the configured repeats; '
                . 'the benchmark cannot compare complete URL coverage.'
            );
        }

        return [
            'mean_ms' => ($bestLatencyTotal / $successfulTargets) / 1000000,
            'adjusted_mean_ms' => ($bestAdjustedLatencyTotal / $successfulTargets) / 1000000,
            'requests' => $totalSamples,
            'successful_targets' => $successfulTargets,
            'total_targets' => $totalTargets,
            'failed' => $failedSamples,
        ];
    }

    private function adjustLatency(int $latency, string $state): int
    {
        if (!$this->waitAfterTrigger
            || $state !== 'enabled'
        ) {
            return $latency;
        }

        return max(0, $latency - 3000000000);
    }

    private function prewarmHomePages(): void
    {
        foreach ($this->homePageUrls as $url) {
            $this->executeCommand(
                ['curl', '-q', '-sS', '-o', '/dev/null', '-L', '-k', '--max-time', '30', $url],
                false,
                'System curl failed while warming a Magento home page: ' . $url,
                true,
                'Curl'
            );
        }
    }

    private function runVegetaAttack(array $target, string $resultPath, string $attackName): void
    {
        if ($target['count'] !== 1) {
            throw new RuntimeException('Each Vegeta attack must contain exactly one target.');
        }
        $this->executeCommand(
            [
                'vegeta', 'attack', '-lazy', '-targets=' . $target['path'],
                '-rate=' . self::VEGETA_RATE, '-duration=' . self::VEGETA_SINGLE_REQUEST_DURATION,
                '-timeout=' . self::VEGETA_TIMEOUT, '-redirects=' . self::VEGETA_REDIRECTS,
                '-max-workers=' . self::VEGETA_MAX_WORKERS, '-insecure',
                '-name=' . $attackName, '-output=' . $resultPath,
            ],
            false,
            'Vegeta attack failed. No result was recorded for this round.'
        );
        if (!is_file($resultPath)
            || filesize($resultPath) === 0
        ) {
            throw new RuntimeException('Vegeta did not produce attack results.');
        }
    }


    private function executeCommand(
        array $arguments,
        bool $capture,
        string $error,
        bool $captureFailureOutput = false,
        string $failureOutputContext = 'Command',
        bool $retryOnGeneratedCodeRmdirWarning = false
    ): array
    {
        $command = implode(' ', array_map('escapeshellarg', $arguments));
        if ($capture) {
            $command .= ' 2>/dev/null';
        } elseif ($captureFailureOutput) {
            $command .= ' 2>&1';
        } else {
            $command .= ' >/dev/null 2>&1';
        }
        $output = [];
        $status = 0;
        if ($this->debug) {
            echo sprintf("Executing %s\n", $command);
        }
        exec($command, $output, $status);
        $this->assertNotInterrupted();
        if ($status !== 0
            && $retryOnGeneratedCodeRmdirWarning
            && strpos(implode(PHP_EOL, $output), 'Warning!rmdir') !== false
        ) {
            $output = [];
            $status = 0;
            if ($this->debug) {
                echo sprintf("Retrying %s after generated/code rmdir warning\n", $command);
            }
            exec($command, $output, $status);
            $this->assertNotInterrupted();
        }
        if ($this->debug) {
            echo sprintf("Finished %s\n", $command);
        }
        if ($status !== 0) {
            if ($captureFailureOutput) {
                $failureOutput = trim(implode(PHP_EOL, $output));
                $error .= sprintf(' %s exit status: %d.', $failureOutputContext, $status);
                if ($failureOutput !== '') {
                    $error .= sprintf(
                        ' %s output: %s',
                        $failureOutputContext,
                        substr($failureOutput, 0, 4000)
                    );
                }
            }
            throw new RuntimeException($error);
        }
        return $output;
    }


    private function printSummary(array $results): void
    {
        echo "\n=== Energetic benchmark summary ===\n";
        echo "TLS certificate verification is disabled for curl and Vegeta requests.\n";
        foreach (['cold', 'hot'] as $phase) {
            if (!isset($results[$phase]['disabled'], $results[$phase]['enabled'])) {
                continue;
            }
            echo sprintf("\n%s requests:\n", ucfirst($phase));
            $this->printMetrics('Energetic disabled', $results[$phase]['disabled']);
            $this->printEnabledMetrics($results[$phase]['enabled']);
            $this->printReportedSavings($results[$phase]['disabled'], $results[$phase]['enabled']);
        }
        $disabled = $this->combine($results, 'disabled');
        $enabled = $this->combine($results, 'enabled');
        if ($disabled !== null
            && $enabled !== null
        ) {
            echo "\nAll measured cold + hot requests (average of per-URL fastest latencies):\n";
            $this->printMetrics('Energetic disabled', $disabled);
            $this->printEnabledMetrics($enabled);
            $this->printReportedSavings($disabled, $enabled);
        }
        echo "\nRestoring modules states\n";
    }

    private function printMetrics(string $label, array $metrics): void
    {
        echo sprintf(
            "  %s: fastest-per-URL mean across %d rounds %.3f ms/request; %d/%d URLs had a success; measured samples %d; failed samples %d\n",
            $label,
            $this->benchmarkRepeats,
            $metrics['mean_ms'],
            $metrics['successful_targets'],
            $metrics['total_targets'],
            $metrics['requests'],
            $metrics['failed']
        );
    }

    private function printEnabledMetrics(array $metrics): void
    {
        if (!$this->waitAfterTrigger) {
            $this->printMetrics('Energetic enabled', $metrics);
            return;
        }

        $this->printMetrics('Energetic enabled (measured)', $metrics);
        $adjustedMetrics = $metrics;
        $adjustedMetrics['mean_ms'] = $metrics['adjusted_mean_ms'];
        $this->printMetrics('Energetic enabled (adjusted for wait_after_trigger)', $adjustedMetrics);
    }

    private function printReportedSavings(array $disabled, array $enabled): void
    {
        $enabledMean = $this->waitAfterTrigger
            ? $enabled['adjusted_mean_ms']
            : $enabled['mean_ms'];
        $label = $this->waitAfterTrigger
            ? 'Average latency saved (adjusted)'
            : 'Average latency saved';
        echo sprintf("  %s: %+.3f ms/request\n", $label, $disabled['mean_ms'] - $enabledMean);
    }

    private function combine(array $results, string $state): ?array
    {
        $latency = 0.0;
        $adjustedLatency = 0.0;
        $requests = 0;
        $successfulTargets = 0;
        $totalTargets = 0;
        $failed = 0;
        foreach (['cold', 'hot'] as $phase) {
            if (!isset($results[$phase][$state])) {
                continue;
            }
            $metrics = $results[$phase][$state];
            $latency += $metrics['mean_ms'] * $metrics['successful_targets'];
            $adjustedLatency += $metrics['adjusted_mean_ms'] * $metrics['successful_targets'];
            $requests += $metrics['requests'];
            $successfulTargets += $metrics['successful_targets'];
            $totalTargets += $metrics['total_targets'];
            $failed += $metrics['failed'];
        }
        if ($successfulTargets === 0) {
            return null;
        }
        return [
            'mean_ms' => $latency / $successfulTargets,
            'adjusted_mean_ms' => $adjustedLatency / $successfulTargets,
            'requests' => $requests,
            'successful_targets' => $successfulTargets,
            'total_targets' => $totalTargets,
            'failed' => $failed,
        ];
    }

    private function removeTemporaryDirectory(): void
    {
        if (!$this->temporaryDirectory
            || !is_dir($this->temporaryDirectory)
        ) {
            return;
        }
        $this->removeDirectoryRecursively($this->temporaryDirectory);
        $this->temporaryDirectory = null;
    }

    private function removeDirectoryRecursively(string $directory): void
    {
        if (is_link($directory)) {
            @unlink($directory);
            return;
        }
        if (!is_dir($directory)) {
            return;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectoryRecursively($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}

try {
    (new EnergeticBenchmarkRunner())->run(
        $benchmarkOptions['debug'],
        $benchmarkOptions['worker_mode'],
        $benchmarkOptions['repeats'],
        $benchmarkOptions['include_customer_targets']
    );
} catch (Throwable $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
