<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Packet\Model\FormDefinition;
use PHPUnit\Framework\TestCase;

final class DefinitionTest extends TestCase
{
    /** @dataProvider origins */
    #[\PHPUnit\Framework\Attributes\DataProvider('origins')]
    public function testOrigin(string $input, ?string $expected): void
    {
        self::assertSame($expected, FormDefinition::origin($input));
    }

    public static function origins(): array
    {
        return [
            ['HTTPS://ExAmple.org:443', 'https://example.org'],
            ['https://site.example:8443', 'https://site.example:8443'],
            ['https://xn--bcher-kva.example', 'https://xn--bcher-kva.example'],
            ['http://127.0.0.1:8090', 'http://127.0.0.1:8090'],
            ['http://[0:0:0:0:0:0:0:1]:80', 'http://[::1]'],
            ['http://example.org', null],
            ['https://example.org/', null],
            ['https://example.org:0', null],
            ['https://example.org:65536', null],
            ['https://example.org?x=y', null],
            ['https://name@example.org', null],
            ['https://example.org https://other.example', null],
            ["https://example.org\r\n", null],
            ['null', null],
            ['https://bad_host.example', null],
            ['https://0127.0.0.1', null],
        ];
    }

    public function testFormsUseStableIdentifiersAndExplicitTypes(): void
    {
        self::assertSame([
            'email' => ['label' => 'Your email', 'type' => 'email', 'required' => true],
            'message' => ['label' => 'Message', 'type' => 'textarea', 'required' => false],
        ], FormDefinition::fields("email | Your email | email | required\r\nmessage|Message|textarea|optional"));
    }

    /** @dataProvider badFields */
    #[\PHPUnit\Framework\Attributes\DataProvider('badFields')]
    public function testBadFieldDefinition(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        FormDefinition::fields($input);
    }

    public static function badFields(): array
    {
        return [
            [''],
            ['_intake_trap|Label|text|required'],
            ['email|Label|email|required'."\n".'email|Duplicate|text|optional'],
            ['email|Label|url|required'],
            ["name|Bad\tLabel|text|optional"],
            ["name|Bad\u{202E}Label|text|optional"],
            ['name|'.str_repeat('é', 51).'|text|optional'],
            [implode("\n", array_map(fn (int $n) => "field_$n|Label|text|required", range(0, 16)))],
            [str_repeat('x', 4097)],
        ];
    }

    public function testNameIsBoundedAndRejectsStructuralControls(): void
    {
        self::assertSame('Contact us', FormDefinition::name(' Contact us '));
        self::assertNull(FormDefinition::name(str_repeat('é', 51)));
        self::assertNull(FormDefinition::name("Line\nBreak"));
        self::assertNull(FormDefinition::name("title\u{2067}"));
    }
}
