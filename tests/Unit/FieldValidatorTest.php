<?php
declare(strict_types=1);

use FileMagician\Modules\Forms\Services\FieldValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FieldValidatorTest extends TestCase
{
    public static function examples(): iterable
    {
        yield 'empty optional field' => [['required'=>false], '', true];
        yield 'empty required field' => [[], '', false];
        yield 'allowed option' => [['choices'=>['one', 'two']], 'two', true];
        yield 'unknown option' => [['choices'=>['one', 'two']], 'other', false];
        yield 'UTF-16 pair' => [['max'=>'2'], '🌿', true];
        yield 'over UTF-16 limit' => [['max'=>'1'], '🌿', false];
        yield 'inclusive numeric range' => [['type'=>'number', 'min'=>'0', 'max'=>'4'], '4', true];
        yield 'below minimum' => [['type'=>'number', 'min'=>'0'], '-1', false];
        yield 'overflow' => [['type'=>'number'], '1e999', false];
        yield 'leap year' => [['type'=>'date'], '2024-02-29', true];
        yield 'invalid calendar date' => [['type'=>'date'], '2025-02-29', false];
        yield 'invalid time' => [['type'=>'time'], '25:30', false];
        yield 'local date and time' => [['type'=>'datetime-local'], '2026-03-01T11:30', true];
        yield 'unsafe URL scheme' => [['type'=>'url'], 'javascript:alert(1)', false];
        yield 'unsupported type' => [['type'=>'file'], 'example', false];
    }

    #[DataProvider('examples')]
    public function testMatchesExportedControls(array $field, string $value, bool $expected): void
    {
        $field += ['type'=>'text', 'required'=>true, 'choices'=>[], 'min'=>'', 'max'=>''];
        self::assertSame($expected, FieldValidator::accepts($field, $value));
    }
}
