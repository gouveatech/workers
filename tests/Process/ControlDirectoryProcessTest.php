<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Process;

use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Supervisor\NativeProcessLauncher;
use GouveaTech\Workers\Supervisor\ProcessOutput;
use GouveaTech\Workers\Supervisor\ProcessSpecification;
use GouveaTech\Workers\Tests\Support\Processes;
use GouveaTech\Workers\Tests\Support\TempDirectory;
use PHPUnit\Framework\TestCase;

final class ControlDirectoryProcessTest extends TestCase
{
    public function testConcurrentProcessesPublishOnlyCompleteControlFiles(): void
    {
        $root = TempDirectory::create('gtw-control-race');
        $directory = ControlDirectory::open($root . DIRECTORY_SEPARATOR . 'control');
        $script = <<<'PHP'
require $argv[1];
$directory = new \GouveaTech\Workers\Control\ControlDirectory($argv[2]);
for ($sequence = 0; $sequence < 200; $sequence++) {
    $directory->writeState('writer', ['pid' => getmypid(), 'sequence' => $sequence, 'state' => 'idle']);
}
PHP;
        $command = array_merge(Processes::phpCommand(), ['-r', $script, dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'vendor'
            . DIRECTORY_SEPARATOR . 'autoload.php', $directory->path()]);
        $launcher = new NativeProcessLauncher();
        $specification = new ProcessSpecification($command, output: ProcessOutput::DISCARD);
        $first = $launcher->launch($specification);
        $second = $launcher->launch($specification);

        Processes::waitUntil(static fn (): bool => !$first->isRunning() && !$second->isRunning(), 20, 'both writers to finish');

        self::assertSame(0, $first->exitCode());
        self::assertSame(0, $second->exitCode());
        $state = $directory->readState('writer');
        self::assertIsArray($state);
        self::assertIsInt($state['pid'] ?? null);
        self::assertGreaterThanOrEqual(0, $state['sequence'] ?? -1);
        self::assertLessThan(200, $state['sequence'] ?? 200);
        self::assertSame('idle', $state['state'] ?? null);
        $temporaryFiles = array_values(array_filter(scandir($directory->path()) ?: [], static fn (string $name): bool => str_starts_with($name, 'gtw')));
        self::assertSame([], $temporaryFiles, 'no partially written temporary files remain after both processes exit');
    }
}
