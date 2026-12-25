<?php

use ESolution\Inventory\Drivers\Costing\FifoDriver;
use ESolution\Inventory\Drivers\Costing\MovingAverageDriver;
use ESolution\Inventory\Drivers\Costing\WeightedAverageDriver;
use ESolution\Inventory\Support\Decimal;

it('normalises int, float and numeric-string input to six-decimal strings', function (): void {
    expect(Decimal::of(3))->toBe('3.000000')
        ->and(Decimal::of(0.1 + 0.2))->toBe('0.300000')
        ->and(Decimal::of(' 123456789012.345678 '))->toBe('123456789012.345678')
        ->and(Decimal::of('-.5'))->toBe('-0.500000')
        ->and(Decimal::of('2.0000005'))->toBe('2.000001')
        ->and(Decimal::of('-2.0000005'))->toBe('-2.000001')
        ->and(Decimal::of('-0.0000001'))->toBe('0.000000');
});

it('rejects values bcmath cannot parse', function (mixed $value): void {
    expect(fn() => Decimal::of($value))->toThrow(DomainException::class);
})->with([
    'non-numeric' => ['abc'],
    'empty' => [''],
    'scientific' => ['1e5'],
    'hex' => ['0x1A'],
    'NaN' => [NAN],
    'INF' => [INF],
    'null' => [null],
    'bool' => [true],
]);

it('does exact arithmetic with half-up rounding and a higher division scale', function (): void {
    expect(Decimal::add('0.1', '0.2'))->toBe('0.300000')
        ->and(Decimal::sub('0.3', '0.2'))->toBe('0.100000')
        ->and(Decimal::mul('123456789012.345678', '3'))->toBe('370370367037.037034')
        ->and(Decimal::div('10', '3'))->toBe('3.333333')
        ->and(Decimal::div('20', '3'))->toBe('6.666667')
        ->and(Decimal::div('10', '3', Decimal::INTERMEDIATE_SCALE))->toBe('3.333333333333')
        ->and(Decimal::cmp(0.1 + 0.2, '0.3'))->toBe(0)
        ->and(Decimal::cmp('0.3', '0.2'))->toBe(1)
        ->and(fn() => Decimal::div('1', '0'))->toThrow(DomainException::class);
});

it('values a large IDR FIFO issue without losing digits', function (): void {
    $result = (new FifoDriver())->issue([['id' => 1, 'qty' => '3', 'unit_cost' => '123456789012.345678']], '3');

    // float: 3 * 123456789012.345678 = 370370367037.037 (digits lost)
    expect($result->amount)->toBe('370370367037.037034')
        ->and($result->unitCost)->toBe('123456789012.345678');
});

it('issues a FIFO quantity at the 0.1 + 0.2 boundary', function (): void {
    // float: 0.1 + 0.2 = 0.30000000000000004 > 0.3, so the issue was rejected as insufficient.
    $result = (new FifoDriver())->issue([['id' => 1, 'qty' => 0.3, 'unit_cost' => 1.0]], 0.1 + 0.2);

    expect($result->quantity)->toBe('0.300000')->and($result->amount)->toBe('0.300000');
});

it('keeps average-cost pools exact on values that do not add up in float', function (): void {
    $weighted = (new WeightedAverageDriver())->issue([
        ['id' => 1, 'qty' => 0.1, 'unit_cost' => 10],
        ['id' => 2, 'qty' => 0.2, 'unit_cost' => 20],
    ], '0.3');
    $moving = (new MovingAverageDriver())->receipt(0.1, 1, 0.2, 10);

    // float: 4.999999999999999 and 0.30000000000000004
    expect($weighted->amount)->toBe('5.000000')
        ->and($moving->quantity)->toBe('0.300000')
        ->and($moving->amount)->toBe('3.000000')
        ->and($moving->unitCost)->toBe('10.000000');
});
