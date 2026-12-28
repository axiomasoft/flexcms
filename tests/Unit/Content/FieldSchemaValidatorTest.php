<?php

declare(strict_types=1);

namespace Tests\Unit\Content;

use FlexCMS\Content\Editing\FieldSchemaValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

#[CoversClass(FieldSchemaValidator::class)]
final class FieldSchemaValidatorTest extends TestCase
{
    public function test_validates_text_constraints_and_rejects_markup_or_code(): void
    {
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'text', 'required' => true, 'max' => 20], 'Hello'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text', 'required' => true], '   '));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text', 'max' => 3], 'abcd'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], 123));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], '<b>bold</b>'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], '{{ $x }}'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], '{!! $x !!}'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], '@include("x")'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], '<?php echo 1;'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], 'javascript:alert(1)'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text'], "bad\0text"));
    }

    public function test_validates_integer_boolean_choice_and_nullability(): void
    {
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'integer', 'min' => 1, 'max' => 10], 5));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'integer', 'min' => 1, 'max' => 10], 0));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'integer', 'min' => 1, 'max' => 10], 11));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'integer'], '5'));

        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'boolean'], false));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'boolean'], 0));

        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'choice', 'values' => ['a', 'b']], 'a'));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'choice', 'values' => ['a', 'b']], 'c'));

        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'text', 'nullable' => true], null));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'text', 'nullable' => false], null));
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'image-use', 'required' => false], null));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'image-use', 'required' => true], null));
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'link', 'required' => false], null));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'unknown-type'], 'anything'));
    }

    public function test_validates_lists_item_keys_and_rejects_object_or_forbidden_code(): void
    {
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'list', 'maxItems' => 2], ['a', 'b']));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'list', 'maxItems' => 1], ['a', 'b']));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'list'], new stdClass));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'list'], ['k' => 'v']));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'list'], ['<script>x</script>']));

        $keyed = ['type' => 'list', 'itemKey' => 'id'];
        self::assertTrue(FieldSchemaValidator::accepts($keyed, [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']]));
        self::assertFalse(FieldSchemaValidator::accepts($keyed, [['id' => 'a'], ['id' => 'a']]));
        self::assertFalse(FieldSchemaValidator::accepts($keyed, [['id' => '']]));
    }

    public function test_validates_image_use_and_link_fields(): void
    {
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'image-use'], ['fileRef' => 'img-1', 'alt' => 'Logo', 'decorative' => false]));
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'image-use'], ['fileRef' => 'img-2', 'alt' => '', 'decorative' => true]));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'image-use'], ['fileRef' => '../img.png', 'alt' => 'Logo', 'decorative' => false]));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'image-use'], ['fileRef' => 'img-1', 'alt' => '', 'decorative' => false]));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'image-use'], ['fileRef' => 'img-1', 'alt' => '<b>x</b>', 'decorative' => false]));

        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'link'], ['label' => 'Docs', 'href' => 'https://example.com']));
        self::assertTrue(FieldSchemaValidator::accepts(['type' => 'link'], ['label' => 'Home', 'nodeId' => 'page-home']));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'link'], ['label' => 'Bad', 'href' => 'http://example.com']));
        self::assertFalse(FieldSchemaValidator::accepts(['type' => 'link'], ['label' => 'Both', 'nodeId' => 'p', 'href' => 'https://example.com']));
    }
}
