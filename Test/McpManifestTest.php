<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use Kanboard\Plugin\Packet\Plugin;
use KanboardTests\units\Base;

/** mcp-tools.json against the plugin and the suite's description rules. */
final class McpManifestTest extends Base
{
    // Kills: a forgotten version bump, a tool naming a handler that is gone, a handler no tool names, a lost dependency.
    public function testTheManifestMatchesThePlugin(): void
    {
        $manifest = self::manifest();
        $plugin = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$plugin['name'], $plugin['version']], [$manifest['plugin'], $manifest['version']]);
        self::assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer']);
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        self::assertContainsOnlyInstancesOf(\Closure::class, $handlers);
        $named = array_merge(...array_map(static fn (array $tool): array => array_column($tool['actions'], 'handler'), $manifest['tools']));
        self::assertSame(array_keys($handlers), $named);
    }

    // Kills: a 1.1 action renamed, moved without a ruling, or given another required argument.
    public function testTheEarlierActionsKeepTheirArguments(): void
    {
        $actions = [];
        foreach (self::manifest()['tools'] as $tool) {
            foreach ($tool['actions'] as $action) {
                $actions[$tool['name'].' '.$action['name']] = $action['params'];
            }
        }
        self::assertSame([
            'packet_forms list' => ['required' => ['project_id'], 'optional' => ['limit', 'offset']],
            'packet_forms validate' => ['required' => ['project_id', 'name', 'body'], 'optional' => []],
            'packet_details list' => ['required' => ['project_id'], 'optional' => ['limit', 'offset']],
            'packet_details inspect' => ['required' => ['project_id', 'form_id'], 'optional' => []],
            'packet_admin create_draft' => ['required' => ['project_id', 'name', 'origin', 'fields'], 'optional' => ['swimlane_id', 'column_id']],
            'packet_admin update_draft' => ['required' => ['project_id', 'form_id'], 'optional' => ['name', 'origin', 'fields', 'swimlane_id', 'column_id']],
            'packet_admin create_resend' => ['required' => ['project_id', 'name'], 'optional' => ['swimlane_id', 'column_id']],
            'packet_rotate rotate_resend' => ['required' => ['project_id', 'form_id'], 'optional' => []],
            'packet_enable enable' => ['required' => ['project_id', 'form_id'], 'optional' => []],
            'packet_disable disable' => ['required' => ['project_id', 'form_id'], 'optional' => []],
        ], $actions);
    }

    // Kills: a write open to read-only tokens, an unconfirmed disable, or a missing full profile.
    public function testToolsDeclareTheirEffectsAndAudience(): void
    {
        $tools = array_column(self::manifest()['tools'], null, 'name');
        $seen = array_map(static fn (array $tool): array => [$tool['profiles'], $tool['readTokens'] ?? false, $tool['annotations'], $tool['confirm'] ?? null], $tools);
        self::assertSame([
            'packet_forms' => [['full', 'admin'], true, ['readOnlyHint' => true], null],
            'packet_details' => [['full', 'admin'], true, ['readOnlyHint' => true], null],
            'packet_admin' => [['full', 'admin'], false, ['readOnlyHint' => false], null],
            'packet_rotate' => [['full', 'admin'], false, ['readOnlyHint' => false, 'destructiveHint' => true], 'form_id'],
            'packet_enable' => [['full', 'admin'], false, ['readOnlyHint' => false, 'destructiveHint' => true], 'form_id'],
            'packet_disable' => [['full', 'admin'], false, ['readOnlyHint' => false, 'destructiveHint' => true], 'form_id'],
        ], $seen);
        foreach ($tools as $name => $tool) {
            $used = array_unique(array_merge(...array_map(static fn (array $action): array => array_merge(...array_values($action['params'])), $tool['actions'])));
            self::assertEqualsCanonicalizing(array_keys($tool['argumentSchemas']), $used, $name);
        }
    }

    // Kills: text over the suite's budget, which some clients cut or drop, and an action no description names.
    public function testTheDescriptionsFitTheBudget(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            self::assertMatchesRegularExpression('/^packet_[a-z]{1,25}$/', $name);
            self::assertMatchesRegularExpression('/^Packet [a-z ]{1,57}$/', $tool['title']);
            $text = $tool['description'];
            self::assertGreaterThanOrEqual(200, strlen($text), $name);
            self::assertLessThanOrEqual(600, strlen($text), $name);
            $sentences = preg_split('/\.\s+/', $text);
            self::assertGreaterThanOrEqual(2, count($sentences), $name);
            self::assertLessThanOrEqual(5, count($sentences), $name);
            self::assertLessThan(250, strlen($sentences[0]), $name);
            self::assertStringContainsString('Packet', $sentences[0]);
            foreach ($tool['actions'] as $action) {
                foreach (explode('_', $action['name']) as $word) {
                    self::assertStringContainsStringIgnoringCase($word, $text, $name.' says '.$action['name']);
                }
            }
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                self::assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name.$argument");
            }
            self::assertLessThan(5000, strlen(json_encode(self::published($tool), JSON_THROW_ON_ERROR)), $name);
        }
    }

    private static function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** The input schema as McpServer publishes it. */
    private static function published(array $tool): array
    {
        $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
        $usage = [];
        foreach ($tool['actions'] as $action) {
            foreach ($action['params'] as $kind => $arguments) {
                foreach ($arguments as $argument) {
                    $usage[$argument][] = "{$action['name']} ($kind)";
                }
            }
        }
        foreach ($usage as $argument => $actions) {
            $schema = $tool['argumentSchemas'][$argument];
            $properties[$argument] = ['description' => trim(($schema['description'] ?? '').' Used by '.implode(', ', $actions).'.')] + $schema;
        }
        if (isset($tool['confirm'])) {
            $properties['confirm'] = ['type' => 'string', 'description' => "Repeat the value of {$tool['confirm']} to confirm."];
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => ['action', 'confirm']];
    }
}
