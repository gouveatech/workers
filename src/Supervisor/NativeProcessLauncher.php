<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

use GouveaTech\Workers\Contract\ProcessHandleInterface;
use GouveaTech\Workers\Contract\ProcessLauncherInterface;
use GouveaTech\Workers\Exception\ProcessLaunchException;

/** Starts children with proc_open() and an argument array, which bypasses the shell on every platform. */
final class NativeProcessLauncher implements ProcessLauncherInterface
{
    public function launch(ProcessSpecification $specification): ProcessHandleInterface
    {
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        if ($specification->output === ProcessOutput::INHERIT && defined('STDOUT') && defined('STDERR')) {
            $descriptors = [0 => ['file', $null, 'r'], 1 => STDOUT, 2 => STDERR];
        } else {
            $descriptors = [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']];
        }
        $environment = null;
        if (!$specification->inheritEnvironment || $specification->environment !== []) {
            $environment = $specification->inheritEnvironment ? self::inherited() : [];
            foreach ($specification->environment as $name => $value) {
                $environment[$name] = $value;
            }
        }
        $process = @proc_open($specification->command, $descriptors, $pipes, $specification->workingDirectory, $environment,
            ['bypass_shell' => true]);
        if (!is_resource($process)) {
            throw new ProcessLaunchException('The worker process could not be started.');
        }
        $status = proc_get_status($process);

        return new NativeProcessHandle($process, $status['pid']);
    }

    /** @return array<string, string> */
    private static function inherited(): array
    {
        $variables = [];
        foreach (getenv() as $name => $value) {
            $variables[$name] = $value;
        }

        return $variables;
    }
}
