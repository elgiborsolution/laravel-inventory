<?php

use ESolution\Inventory\Drivers\Costing\FifoDriver;
use ESolution\Inventory\Drivers\Costing\MovingAverageDriver;
use ESolution\Inventory\Drivers\Costing\WeightedAverageDriver;
use ESolution\Inventory\Enums\ValuationMethod;

it('calculates FIFO allocations in supplied layer order', function (): void {
    $result = (new FifoDriver())->issue([
        ['id' => 10, 'qty' => 2.0, 'unit_cost' => 5.0],
        ['id' => 11, 'qty' => 5.0, 'unit_cost' => 8.0],
    ], 4.0);

    expect($result->amount)->toBe('26.000000')
        ->and($result->unitCost)->toBe('6.500000')
        ->and($result->allocations)->toHaveCount(2);
});

it('keeps weighted average and moving average as separate drivers', function (): void {
    $weighted = new WeightedAverageDriver();
    $moving = new MovingAverageDriver();

    $weightedReceipt = $weighted->receipt(10, 50, 10, 15);
    $movingReceipt = $moving->receipt(10, 50, 10, 15);

    expect($weighted->method())->toBe(ValuationMethod::WEIGHTED_AVERAGE)
        ->and($moving->method())->toBe(ValuationMethod::MOVING_AVERAGE)
        ->and($weightedReceipt->unitCost)->toBe('10.000000')
        ->and($movingReceipt->unitCost)->toBe('10.000000');
});

it('values a weighted-average issue at the aggregate unit cost of the supplied layers', function (): void {
    $result = (new WeightedAverageDriver())->issue([
        ['id' => 1, 'qty' => 10.0, 'unit_cost' => 40000.0],
        ['id' => 2, 'qty' => 10.0, 'unit_cost' => 50000.0],
    ], 5.0);

    expect($result->unitCost)->toBe('45000.000000')
        ->and($result->amount)->toBe('225000.000000')
        ->and(fn() => (new WeightedAverageDriver())->issue([['id' => 1, 'qty' => 1.0, 'unit_cost' => 1.0]], 2.0))
        ->toThrow(DomainException::class);
});

it('recalculates the moving average on receipt and issues at the current average', function (): void {
    $driver = new MovingAverageDriver();
    $receipt = $driver->receipt(10, 400000, 10, 50000);
    $issue = $driver->issue([['id' => 0, 'qty' => $receipt->quantity, 'unit_cost' => $receipt->unitCost]], 5.0);

    expect($receipt->quantity)->toBe('20.000000')
        ->and($receipt->amount)->toBe('900000.000000')
        ->and($receipt->unitCost)->toBe('45000.000000')
        ->and($issue->amount)->toBe('225000.000000')
        ->and(fn() => $driver->issue([['id' => 0, 'qty' => 1.0, 'unit_cost' => 1.0]], 2.0))->toThrow(DomainException::class)
        ->and(fn() => $driver->receipt(0, 0, 0, 1))->toThrow(InvalidArgumentException::class);
});

it('rejects FIFO issues beyond the supplied layers and non-positive quantities', function (): void {
    expect(fn() => (new FifoDriver())->issue([['id' => 1, 'qty' => 1.0, 'unit_cost' => 1.0]], 2.0))->toThrow(DomainException::class, 'Insufficient')
        ->and(fn() => (new FifoDriver())->receipt(0, 0, 0, 1))->toThrow(InvalidArgumentException::class);
});
