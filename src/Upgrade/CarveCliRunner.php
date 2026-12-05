<?php

declare(strict_types=1);

namespace WpCarve\Upgrade;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;

final class CarveCliRunner implements UpgradeRunner
{
    /**
     * @param array<int, string> $command
     *
     * @throws \RuntimeException
     */
    public function __construct(private array $command = ['carve'])
    {
        if ($command === []) {
            throw new RuntimeException('Carve command is empty.');
        }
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
        $dir = sys_get_temp_dir() . '/wpcarve-upgrade-' . bin2hex(random_bytes(12));
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot create upgrade directory.');
        }
        $paths = [];
        try {
            foreach ($sources as $key => $source) {
                $path = $dir . '/' . count($paths) . '.crv';
                if (file_put_contents($path, $source) === false) {
                    throw new RuntimeException('Cannot write upgrade input.');
                }
                $paths[$key] = $path;
            }
            // stderr goes to a file: reading two pipes in turn can block once the other one fills.
            $errorLog = $dir . '/stderr.log';
            $process = proc_open([...$this->command, 'upgrade', '--write', '--json', ...array_values($paths)], [1 => ['pipe', 'w'], 2 => ['file', $errorLog, 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot start Carve CLI.');
            }
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $exit = proc_close($process);
            $stderr = (string)@file_get_contents($errorLog);
            $data = json_decode((string)$stdout, true);
            if ($exit === 2 || !is_array($data) || !is_array($data['files'] ?? null)) {
                throw new RuntimeException('Carve CLI failed: ' . trim((string)$stderr));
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
                    throw new RuntimeException('Carve CLI returned incomplete results: ' . trim((string)$stderr));
                }
                $results[$key] = new UpgradeResult($sources[$key], in_array($file['check'], ['pass', 'explained'], true) ? $output : $sources[$key], (bool)($file['changed'] ?? false), $file['check'], is_array($file['records'] ?? null) ? $file['records'] : []);
            }

            return $results;
        } finally {
            foreach ([...array_values($paths), $dir . '/stderr.log'] as $path) {
                @unlink($path);
            }
            @rmdir($dir);
        }
    }
}
