<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet;

use Kanboard\Core\Plugin\Base;

final class Plugin extends Base
{
    public function initialize(): void {}

    public function getPluginName(): string { return 'Packet'; }
    public function getPluginVersion(): string { return '1.0.0'; }
    public function getPluginAuthor(): string { return 'Carmelo Santana'; }
    public function getPluginDescription(): string { return 'Accept website form submissions as Kanboard tasks.'; }
    public function getPluginHomepage(): string { return 'https://github.com/carmelosantana/kanboard-packet'; }
    public function getPluginLicense(): string { return 'MIT'; }
    public function getCompatibleVersion(): string { return '>=1.2.47'; }
}
