<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Plugin\Packet\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

final class PluginTest extends TestCase
{
    public function testMetadataMatchesTheManifest(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        $plugin = new Plugin(new Container());
        self::assertSame($manifest['name'], $plugin->getPluginName());
        self::assertSame($manifest['version'], $plugin->getPluginVersion());
        self::assertSame($manifest['kanboard_version'], $plugin->getCompatibleVersion());
        self::assertSame($manifest['homepage'], $plugin->getPluginHomepage());
        self::assertSame($manifest['license'], $plugin->getPluginLicense());
    }
}
