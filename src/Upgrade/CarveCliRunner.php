<?php

declare(strict_types=1);

namespace WpCarve\Upgrade;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use WP_CLI\Process;

final class CarveCliRunner implements UpgradeRunner
{
    /**
     * @var callable(string): array{int, string}
     */
    private $execute;

    /**
     * @param array<int, string> $command
     * @param (callable(string): array{int, string})|null $execute Runs a shell command, returns its exit code and stdout.
     *
     * @throws \RuntimeException
     */
    public function __construct(private array $command = ['carve'], ?callable $execute = null)
    {
        if ($command === []) {
            throw new RuntimeException('Carve command is empty.');
        }
        $this->execute = $execute ?? static function (string $shell): array {
            if (!class_exists(Process::class)) {
                throw new RuntimeException('The Carve upgrade runs under WP-CLI only.');
            }
            // The environment is passed on, so PATH still finds node and carve.
            $run = Process::create($shell, null, getenv())->run();

            return [(int)$run->return_code, (string)$run->stdout];
        };
    }

    public function run(array $sources): array
    {
        $results = [];
        foreach (array_chunk($sources, 100, true) as $chunk) {
            $results += $this->runChunk($chunk);
        }

        return $results;
    }

    /**
     * @param array<string, string> $sources
     *
     * @throws \RuntimeException
     *
     * @return array<string, \WpCarve\Upgrade\UpgradeResult>
     */
    private function runChunk(array $sources): array
    {
        $prefix = get_temp_dir() . 'wpcarve-upgrade-' . bin2hex(random_bytes(12)) . '-';
        $errorLog = $prefix . 'stderr.log';
        $paths = [];
        try {
            self::createPrivate($errorLog);
            foreach ($sources as $key => $source) {
                $path = $prefix . count($paths) . '.crv';
                self::createPrivate($path);
                $paths[$key] = $path;
                if (file_put_contents($path, $source) === false) {
                    throw new RuntimeException('Cannot write upgrade input.');
                }
            }
            $args = [...$this->command, 'upgrade', '--write', '--json', ...array_values($paths)];
            // stderr goes to a file: reading two pipes in turn can block once the other one fills.
            [$exit, $stdout] = ($this->execute)(implode(' ', array_map('escapeshellarg', $args)) . ' 2>' . escapeshellarg($errorLog));
            $stderr = is_file($errorLog) ? (string)file_get_contents($errorLog) : '';
            $data = json_decode($stdout, true);
            if ($exit === 2 || !is_array($data) || !is_array($data['files'] ?? null)) {
                throw new RuntimeException('Carve CLI failed: ' . trim($stderr));
            }
            $files = [];
            foreach ($data['files'] as $file) {
                if (is_array($file) && is_string($file['file'] ?? null)) {
                    $files[$file['file']] = $file;
                }
            }
            $results = [];
            foreach ($paths as $key => $path) {
                $file = $files[$path] ?? null;
                $output = file_get_contents($path);
                if (!is_array($file) || !is_string($output) || !is_string($file['check'] ?? null)) {
                    throw new RuntimeException('Carve CLI returned incomplete results: ' . trim($stderr));
                }
                $results[$key] = new UpgradeResult($sources[$key], in_array($file['check'], ['pass', 'explained'], true) ? $output : $sources[$key], (bool)($file['changed'] ?? false), $file['check'], is_array($file['records'] ?? null) ? $file['records'] : []);
            }

            return $results;
        } finally {
            foreach ([...array_values($paths), $errorLog] as $path) {
                if (is_file($path)) {
                    wp_delete_file($path);
                }
            }
        }
    }

    /**
     * The temp dir can be shared with other local users, and the sources may be
     * private posts: create each file empty and owner-only before writing to it.
     *
     * @throws \RuntimeException
     */
    private static function createPrivate(string $path): void
    {
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new RuntimeException('Cannot create upgrade file.');
        }
        fclose($handle);
        if (!chmod($path, 0600)) {
            throw new RuntimeException('Cannot restrict upgrade file.');
        }
    }
}
