<?php
declare(strict_types=1);

use AryaHub\Http\HttpException;
use AryaHub\Http\Validator;

final class ValidatorTest extends TestCase
{
    private function issues(array $data, array $rules): array
    {
        try { Validator::validate($data, $rules); } catch (HttpException $e) { $this->assertSame(400, $e->status); $this->assertSame('VALIDATION_ERROR', $e->errorCode); return $e->details; }
        $this->fail('expected a validation error');
    }

    public function testAcceptsValidInputAndNormalises(): void
    {
        $r = Validator::validate(['email' => '  Ada@Example.TEST ', 'n' => 5, 'ok' => true], [
            'email' => ['type' => 'string', 'trim' => true, 'lower' => true, 'email' => true, 'required' => true], 'n' => ['type' => 'int', 'min' => 1, 'max' => 9], 'ok' => ['type' => 'bool'],
        ]);
        $this->assertSame(['email' => 'ada@example.test', 'n' => 5, 'ok' => true], $r);
    }

    public function testUnknownFieldsAreRejectedSoMassAssignmentIsImpossible(): void
    {
        $i = $this->issues(['name' => 'x', 'role' => 'admin', 'xp' => 9999, 'score' => 100], ['name' => ['type' => 'string']]);
        $this->assertSame(['role', 'xp', 'score'], array_column($i, 'field'));
    }

    public function testRequiredTypesLengthsAndFormats(): void
    {
        $rules = ['a' => ['type' => 'string', 'required' => true, 'min' => 3, 'max' => 5], 'b' => ['type' => 'int', 'min' => 1], 'c' => ['type' => 'string', 'email' => true], 'd' => ['type' => 'string', 'enum' => ['x', 'y']], 'e' => ['type' => 'string', 'uuid' => true], 'f' => ['type' => 'bool'], 'g' => ['type' => 'string', 'regex' => '/^\d+$/', 'message' => 'Digits only.']];
        $this->assertSame(['a'], array_column($this->issues([], $rules), 'field'));
        $f = array_column($this->issues(['a' => 'ab', 'b' => '7', 'c' => 'nope', 'd' => 'z', 'e' => '123', 'f' => 'yes', 'g' => 'abc'], $rules), 'field');
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g'], $f);
        $this->assertSame(['a'], array_column($this->issues(['a' => 'toolong'], $rules), 'field'));
        $this->assertSame(['a'], array_column($this->issues(['a' => 12345], $rules), 'field'), 'numbers are not accepted as strings');
    }

    public function testMultibyteLengthCountsCharactersNotBytes(): void
    {
        $r = Validator::validate(['n' => 'آریا'], ['n' => ['type' => 'string', 'min' => 4, 'max' => 4]]);
        $this->assertSame('آریا', $r['n']);
    }

    public function testBodyMustBeAnObject(): void
    {
        $this->assertThrows(HttpException::class, fn() => Validator::validate([1, 2, 3], ['a' => []]));
        $this->assertThrows(HttpException::class, fn() => Validator::validate('text', ['a' => []]));
        $this->assertSame([], Validator::validate([], ['a' => ['type' => 'string']]));
    }

    public function testNullCountsAsAbsent(): void
    {
        $this->assertSame([], Validator::validate(['a' => null], ['a' => ['type' => 'string']]));
        $this->assertSame(['a'], array_column($this->issues(['a' => null], ['a' => ['type' => 'string', 'required' => true]]), 'field'));
    }

    public function testQueryStringIntegersAreCoerced(): void
    {
        $r = Validator::query(['page' => '3', 'q' => 'abc'], ['page' => ['type' => 'int', 'min' => 1], 'q' => ['type' => 'string']]);
        $this->assertSame(3, $r['page']);
        $this->assertThrows(HttpException::class, fn() => Validator::query(['page' => 'x'], ['page' => ['type' => 'int']]));
        $this->assertThrows(HttpException::class, fn() => Validator::query(['evil' => '1'], ['page' => ['type' => 'int']]));
    }

    public function testExplicitNullClearsOnlyNullableFieldsAndAbsentStaysAbsent(): void
    {
        $rules = ['a' => ['type' => 'string', 'nullable' => true], 'b' => ['type' => 'string'], 'c' => ['type' => 'string', 'nullable' => true], 'd' => ['type' => 'string', 'nullable' => true, 'required' => true], 'n' => ['type' => 'int', 'nullable' => true]];
        $r = Validator::validate(['a' => null, 'b' => null, 'd' => 'x', 'n' => null], $rules);
        $this->assertSame(['a' => null, 'd' => 'x', 'n' => null], $r, 'null on a nullable field is kept (clear); null on a plain field is ignored; an absent key is not in the result');
        $this->assertTrue(!array_key_exists('c', $r) && !array_key_exists('b', $r));
        $this->assertSame(['d'], array_column($this->issues(['d' => null], $rules), 'field'), 'required beats nullable');
        $this->assertSame(['d'], array_column($this->issues(['a' => 'x'], $rules), 'field'));
    }
}
