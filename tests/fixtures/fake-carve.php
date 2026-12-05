<?php

declare(strict_types=1);

if (array_slice($argv, 1, 3) !== ['upgrade', '--write', '--json']) {
    exit(2);
}
$files = [];
foreach (array_slice($argv, 4) as $path) {
    file_put_contents($path, 'new');
    $files[] = ['file' => $path, 'changed' => true, 'check' => 'pass', 'records' => [['entry' => 'U-055', 'line' => 1, 'message' => 'rewritten']]];
}
echo json_encode(['engine01' => '0.1', 'files' => $files]);
