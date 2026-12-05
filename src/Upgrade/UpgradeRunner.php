<?php

declare(strict_types=1);

namespace WpCarve\Upgrade;

if (!defined('ABSPATH')) {
    exit;
}

interface UpgradeRunner
{
    /**
     * @param array<string, string> $sources
     *
     * @return array<string, \WpCarve\Upgrade\UpgradeResult>
     */
    public function run(array $sources): array;
}
