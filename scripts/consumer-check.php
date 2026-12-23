<?php

declare(strict_types=1);

/**
 * Installs the package as a consumer would: archives the committed HEAD with `git archive` (what GitHub serves
 * as the dist ZIP of a tag, honouring export-ignore), installs it in a temporary project with stable Packagist
 * dependencies only, checks the distributed file set and the minimal dependency set, runs a real SQLite worker
 * smoke test with the standard and the authoritative class-map autoloader, then adds the optional integrations,
 * loads them and runs the example. Commit first: uncommitted changes are not part of the archive.
 * Usage: php scripts/consumer-check.php (Adapted from gouveatech/ui-live scripts/consumer-check.php.)
 */

$root = dirname(__DIR__);
$version = '0.1.0';
$work = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-workers-consumer-' . bin2hex(random_bytes(4));
if (!mkdir($work . DIRECTORY_SEPARATOR . 'app', 0700, true)) {
    fwrite(STDERR, "Could not create the consumer directory.\n");
    exit(2);
}

/**
 * @param list<string> $command
 * @return array{int, string}
 */
function runCommand(array $command, string $cwd): array
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        fwrite(STDERR, 'Could not start: ' . $command[0] . "\n");
        exit(2);
    }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out];
}

function failCheck(string $message, string $output = ''): never
{
    fwrite(STDERR, $message . "\n" . $output . "\n");
    exit(1);
}

function composerBinary(): string
{
    $names = PHP_OS_FAMILY === 'Windows' ? ['composer.bat', 'composer.cmd', 'composer.exe'] : ['composer'];
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
        foreach ($names as $name) {
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if ($directory !== '' && is_file($candidate)) {
                return $candidate;
            }
        }
    }
    failCheck('Composer was not found on PATH.');
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);

        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            removeTree($path . DIRECTORY_SEPARATOR . $entry);
        }
    }
    @rmdir($path);
}

$composer = composerBinary();
$zip = $work . DIRECTORY_SEPARATOR . 'workers.zip';
[$code, $out] = runCommand(['git', 'archive', '--format=zip', '--prefix=workers/', '--output=' . $zip, 'HEAD'], $root);
if ($code !== 0 || !is_file($zip)) {
    failCheck('git archive failed', $out);
}

$metadata = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
if (!is_array($metadata) || !is_array($metadata['require'] ?? null) || !is_array($metadata['autoload'] ?? null) || !is_string($metadata['name'] ?? null)) {
    failCheck('composer.json lacks name, require or autoload');
}
$consumer = [
    'name' => 'consumer/workers-check',
    'description' => 'Temporary consumer check for the GouveaTech Workers archive.',
    'license' => 'MIT',
    'repositories' => [
        ['type' => 'package', 'package' => [
            'name' => $metadata['name'],
            'version' => $version,
            'dist' => ['type' => 'zip', 'url' => $zip],
            'require' => $metadata['require'],
            'autoload' => $metadata['autoload'],
        ]],
    ],
    'require' => [$metadata['name'] => $version],
    'minimum-stability' => 'stable',
    'prefer-stable' => true,
    'config' => ['allow-plugins' => false],
];
file_put_contents($work . '/app/composer.json', json_encode($consumer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
foreach ([
    'install' => [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'],
    'validate' => [$composer, 'validate', '--strict'],
    'audit' => [$composer, 'audit', '--locked', '--no-interaction'],
] as $step => $command) {
    [$code, $out] = runCommand($command, $work . '/app');
    if ($code !== 0) {
        failCheck('consumer ' . $step . ' failed', $out);
    }
    echo 'ok  composer ', $step, PHP_EOL;
}

$installed = $work . '/app/vendor/gouveatech/workers';
foreach (['src/Worker.php', 'src/Supervisor/Supervisor.php', 'src/Integration/Console/WorkerCommands.php', 'examples/demo.php',
    'examples/console.php', 'README.md', 'LICENSE', 'SECURITY.md', 'CHANGELOG.md', 'CONTRIBUTING.md', 'docs/ARCHITECTURE.md',
    'docs/THREAT-MODEL.md', 'docs/ai/README.md', 'llms.txt', 'composer.json'] as $expected) {
    if (!is_file($installed . '/' . $expected)) {
        failCheck('missing from the distributed package: ' . $expected);
    }
}
foreach (['tests', 'scripts', '.github', '.gt-agentes', 'composer.lock', 'phpunit.xml.dist', 'phpunit.integration.xml.dist',
    'phpstan.neon.dist', 'docs/mission', 'vendor', '.gtaudit-policy.json'] as $unexpected) {
    if (file_exists($installed . '/' . $unexpected)) {
        failCheck('must not be distributed: ' . $unexpected);
    }
}
echo "ok  distributed file set\n";

$lock = json_decode((string) file_get_contents($work . '/app/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$names = [];
foreach (is_array($lock) && is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $package) {
    if (is_array($package) && is_string($package['name'] ?? null)) {
        $names[] = $package['name'];
    }
}
sort($names);
if ($names !== ['gouveatech/core', 'gouveatech/queues', 'gouveatech/workers', 'psr/container']) {
    failCheck('unexpected dependency set: ' . implode(', ', $names));
}
echo "ok  minimal dependencies: ", implode(', ', $names), PHP_EOL;

$smoke = <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';
use Composer\InstalledVersions;
use GouveaTech\Queues\{Envelope, JobContext, Message};
use GouveaTech\Queues\Contract\{HandlerResolverInterface, JobHandlerInterface, QueueDriverInterface};
use GouveaTech\Queues\Driver\{PdoQueueDriver, PdoQueueSchema};
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\{StopReason, WorkerExitCode, WorkerFactory, WorkerOptions};
$db = sys_get_temp_dir() . '/gtw-consumer-' . bin2hex(random_bytes(4)) . '.sqlite';
$connections = new class ($db) implements ConnectionFactoryInterface {
    public function __construct(private readonly string $db) {}
    public function connect(): QueueDriverInterface { return new PdoQueueDriver(new PDO('sqlite:' . $this->db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])); }
};
$handler = new class implements JobHandlerInterface { public int $runs = 0; public function handle(JobContext $context, array $payload): void { $this->runs++; } };
$handlers = new class ($handler) implements HandlerResolverInterface { public function __construct(private readonly JobHandlerInterface $h) {} public function resolve(string $handler): JobHandlerInterface { return $this->h; } };
PdoQueueSchema::install(new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
$driver = $connections->connect();
foreach ([1, 2, 3] as $n) { $driver->enqueue(Envelope::initial(new Message('consumer.job', ['n' => $n]), new DateTimeImmutable())); }
$result = (new WorkerFactory($connections, $handlers))->create(new WorkerOptions())->drain();
unset($driver);
@unlink($db);
$checks = [
    'drained' => $result->reason === StopReason::QUEUES_EMPTY && $result->exitCode() === WorkerExitCode::STOPPED,
    'three jobs' => $handler->runs === 3 && $result->stats->jobsCompleted === 3,
    'optional integrations absent' => !InstalledVersions::isInstalled('gouveatech/console') && !InstalledVersions::isInstalled('gouveatech/logging') && !InstalledVersions::isInstalled('gouveatech/events') && !InstalledVersions::isInstalled('gouveatech/multitenant'),
];
foreach ($checks as $name => $ok) { echo ($ok ? 'ok  ' : 'FAIL ') . $name . PHP_EOL; }
exit(in_array(false, $checks, true) ? 1 : 0);
PHP;
file_put_contents($work . '/app/smoke.php', $smoke);

$autoloads = static function (string $label, array $scripts) use ($work, $composer): void {
    foreach (['standard' => ['dump-autoload'], 'authoritative class-map' => ['dump-autoload', '--classmap-authoritative']] as $kind => $arguments) {
        [$code, $out] = runCommand(array_merge([$composer], $arguments, ['--no-interaction']), $work . '/app');
        if ($code !== 0) {
            failCheck($kind . ' autoload dump failed', $out);
        }
        foreach ($scripts as $script) {
            [$code, $out] = runCommand([PHP_BINARY, $script], $work . '/app');
            echo $out;
            if ($code !== 0) {
                failCheck($label . ' with ' . $kind . ' autoload: ' . basename($script) . ' failed from the installed package');
            }
        }
        echo 'ok  ', $label, ' with ', $kind, ' autoload', PHP_EOL;
    }
};
$autoloads('minimal consumer', [$work . '/app/smoke.php']);

[$code, $out] = runCommand([$composer, 'require', 'gouveatech/console:^0.1.1', 'gouveatech/logging:^0.1.0', 'gouveatech/events:^0.1.0',
    'gouveatech/multitenant:^0.1.0', 'psr/log:^3.0', 'psr/event-dispatcher:^1.0', '--no-interaction', '--no-progress', '--prefer-dist'], $work . '/app');
if ($code !== 0) {
    failCheck('optional integrations install failed', $out);
}
[$code, $out] = runCommand([$composer, 'audit', '--locked', '--no-interaction'], $work . '/app');
if ($code !== 0) {
    failCheck('consumer audit failed after the optional integrations', $out);
}
$integrations = <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';
$classes = [
    \GouveaTech\Workers\Integration\Console\WorkerCommands::class,
    \GouveaTech\Workers\Integration\Logging\LoggerObserver::class,
    \GouveaTech\Workers\Integration\Events\EventDispatcherObserver::class,
    \GouveaTech\Workers\Integration\Multitenant\TenantScopeGuard::class,
    \GouveaTech\Workers\Integration\Core\ApplicationWorkerRunner::class,
];
$missing = array_filter($classes, static fn (string $class): bool => !class_exists($class));
echo $missing === [] ? "ok  integrations load\n" : 'FAIL missing: ' . implode(', ', $missing) . "\n";
exit($missing === [] ? 0 : 1);
PHP;
file_put_contents($work . '/app/integrations.php', $integrations);
$autoloads('integrations and example', [$work . '/app/integrations.php', $installed . '/examples/demo.php']);

removeTree($work);
echo "consumer check passed\n";
