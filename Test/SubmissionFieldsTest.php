<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Packet\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Packet\Model\FormDefinition;
use Kanboard\Plugin\Packet\Model\SubmissionFields;
use PHPUnit\Framework\TestCase;

final class SubmissionFieldsTest extends TestCase
{
    /** @dataProvider badBodies */
    #[\PHPUnit\Framework\Attributes\DataProvider('badBodies')]
    public function testMalformedBodies(string $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        SubmissionFields::decode($body);
    }

    public static function badBodies(): array
    {
        return [
            ['name=hello&n%61me=other'],
            ['name[]=hello'],
            ['name=hello%ZZ'],
            ['name=%FF'],
            ['name=%00'],
            ['name=%C2%85'],
            ['name'],
            ['name=1&'],
            [str_repeat('x', 16385)],
            [implode('&', array_map(fn (int $n) => "field_$n=0", range(0, 17)))],
        ];
    }

    public function testDecodesAndValidatesMappedValues(): void
    {
        $fields = FormDefinition::fields("email|Email|email|required\nmessage|Message|textarea|optional");
        $values = SubmissionFields::decode('email=a%2Bb%40example.org&message=First%0D%0ALine%09two&_intake_trap=');
        self::assertSame([
            'values' => ['email' => 'a+b@example.org', 'message' => "First\nLine\ttwo"],
            'errors' => [],
        ], SubmissionFields::validate($fields, $values));
    }

    public function testRejectsUnknownAndInvalidValuesWithoutEchoingThem(): void
    {
        $fields = FormDefinition::fields("email|Email|email|required\nname|Name|text|optional\nmessage|Message|textarea|optional");
        self::assertSame([
            'values' => [],
            'errors' => ['email' => 'invalid', 'name' => 'invalid', 'message' => 'too_long', '_form' => 'unknown_field'],
        ], SubmissionFields::validate($fields, [
            'email' => 'Nope',
            'name' => "Name\nnext",
            'message' => str_repeat('x', 8193),
            'project_id' => '1',
        ]));
    }

    public function testEmptyOptionalSubmissionHasAFormError(): void
    {
        $fields = FormDefinition::fields('message|Message|textarea|optional');
        self::assertSame(['values' => [], 'errors' => ['_form' => 'empty']],
            SubmissionFields::validate($fields, ['message' => '  ']));
    }

    public function testDescriptionUsesOneLiteralCodeBlock(): void
    {
        $fields = FormDefinition::fields('message|Message|textarea|required');
        $description = SubmissionFields::description($fields, ['message' => "Line one\n\nLine two\n"]);
        self::assertSame("    Message:\n    Line one\n    \n    Line two\n    ", $description);
    }
}
