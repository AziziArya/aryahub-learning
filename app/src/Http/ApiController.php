<?php
declare(strict_types=1);

namespace AryaHub\Http;

/** Small shared helpers for JSON controllers (Wave 2 onwards). Authorization itself is the Kernel's job (route `auth` option). */
abstract class ApiController
{
    protected const PAGE = ['page' => ['type' => 'int', 'min' => 1], 'pageSize' => ['type' => 'int', 'min' => 1, 'max' => 100]];

    protected function me(Request $r): Principal { return $r->principal ?? throw HttpException::unauthorized(); }

    /** @param array<string, string> $p */
    protected static function id(array $p, string $k = 'id'): string
    {
        Validator::validate([$k => $p[$k] ?? ''], [$k => ['type' => 'string', 'uuid' => true, 'required' => true]]);
        return $p[$k];
    }

    /** @param array<string, mixed> $q validated query @return array{0: int, 1: int} page, size */
    protected static function paging(array $q, int $default = 25): array { return [$q['page'] ?? 1, $q['pageSize'] ?? $default]; }

    /** @param array<string, mixed> $v */
    protected static function number(mixed $v, string $field, float $min, float $max): float
    {
        if ((!is_int($v) && !is_float($v)) || $v < $min || $v > $max) { throw HttpException::validation([['field' => $field, 'message' => "Must be a number from $min to $max."]]); }
        return (float) $v;
    }
}
