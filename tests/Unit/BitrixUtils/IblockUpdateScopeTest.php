<?php

declare(strict_types=1);

use Bitrix\Catalog\Product\Sku;
use Bitrix\Iblock\PropertyIndex\Manager;
use Bitrix\Main\Loader;
use Hipot\BitrixUtils\Iblock\IblockUpdateScope as Scope;

require_once dirname(__DIR__, 2) . '/Stubs/CIBlock.php';
require_once dirname(__DIR__, 2) . '/Stubs/IblockUpdate.php';

beforeEach(function () {
	$this->modulesBefore = Loader::$modules;
	Loader::$modules['catalog'] = true;
	Sku::$fail = '';
	Sku::$runs = 0;
	Manager::$runs = CIBlock::$clearedTags = [];
});

afterEach(function () {
	Loader::$modules = $this->modulesBefore;
	expect(Manager::$depth)->toBe(0)
		->and(Sku::$depth)->toBe(0)
		->and(CIBlock::$disabledTags)->toBe([]);
});

it('releases partially initialized indexing and allows a new job without catalog', function () {
	Sku::$fail = 'begin';
	expect(fn() => Scope::run(2, fn() => false))->toThrow(RuntimeException::class, 'begin');
	expect(Manager::$depth)->toBe(0)->and(Manager::$runs)->toBe([]);
	Loader::$modules['catalog'] = false;
	expect(Scope::run(3, fn() => false))->toBeFalse()
		->and(Manager::$runs)->toBe([3])->and(Sku::$runs)->toBe(0);
});

it('flushes each affected iblock once despite a failed SKU calculation', function () {
	Sku::$fail = 'calculate';
	expect(fn() => Scope::run(2, static function () {
		Scope::run(3, fn() => null);
		Scope::run(2, fn() => null);
		expect(CIBlock::$clearedTags)->toBe([])->and(Manager::$runs)->toBe([]);
	}))->toThrow(RuntimeException::class, 'calculate');
	expect(Manager::$runs)->toBe([2, 3])
		->and(CIBlock::$clearedTags)->toBe([2, 3])
		->and(Sku::$runs)->toBe(1);
});

it('keeps the callback error when cleanup also fails', function () {
	Sku::$fail = 'calculate';
	expect(fn() => Scope::run(2, fn() => throw new LogicException('original')))
		->toThrow(LogicException::class, 'original');
	expect(Manager::$runs)->toBe([2]);
});
