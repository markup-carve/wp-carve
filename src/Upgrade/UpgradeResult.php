<?php

declare(strict_types=1);

namespace WpCarve\Upgrade;

if (!defined('ABSPATH')) {
    exit;
}

final readonly class UpgradeResult
{
    public bool $writable;

    /**
     * @param string $original
     * @param string $output
     * @param bool $changed
     * @param string $check
     * @param array<int, array<string, mixed>> $records
     */
    public function __construct(
        public string $original,
        public string $output,
        public bool $changed,
        public string $check,
        public array $records,
    ) {
        $this->writable = in_array($check, ['pass', 'explained'], true);
    }

    public function writable(): bool
    {
        return $this->writable;
    }
}
