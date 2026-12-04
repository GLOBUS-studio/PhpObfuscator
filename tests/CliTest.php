<?php

declare(strict_types=1);

namespace GLOBUSstudio\PhpObfuscator\Tests;

use GLOBUSstudio\PhpObfuscator\Tests\Support\PhpRunner;
use PHPUnit\Framework\TestCase;

final class CliTest extends TestCase
{
    /**
     * @param list<string> $arguments
     * @return array{0:string, 1:string, 2:int}
     */
    private function runCli(array $arguments, string $stdin = ''): array
    {
        $binary = dirname(__DIR__) . '/bin/php-obfuscate';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($binary);
        foreach ($arguments as $argument) {
            $command .= ' ' . escapeshellarg($argument);
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to start php-obfuscate.');
        }

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return [(string) $stdout, (string) $stderr, $exitCode];
    }

    public function testVersionFlagReportsPackageVersion(): void
    {
        [$stdout, $stderr, $exitCode] = $this->runCli(['--version']);

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertMatchesRegularExpression('/^php-obfuscate \S+/', trim($stdout));
    }

    public function testReadsFromStdinAndWritesPhpCode(): void
    {
        [$stdout, $stderr, $exitCode] = $this->runCli(
            ['--no-eval-wrap', '--seed=1', '-'],
            "<?php echo 'cli';",
        );

        $this->assertSame(0, $exitCode, $stderr);
        $this->assertSame('cli', PhpRunner::run($stdout));
    }
}
