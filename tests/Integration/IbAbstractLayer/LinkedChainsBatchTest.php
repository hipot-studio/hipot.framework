<?php

declare(strict_types=1);

use Hipot\IbAbstractLayer\IblockElemLinkedChains as Chains;

require_once dirname(__DIR__, 2) . '/Support/ChainProbe.php';

beforeAll(function () {
	Bitrix\Main\Loader::requireModule('iblock');
});

it('counts both legacy and D7 queries exactly once', function () {
	$sql = ChainProbe::sql(static function () {
		global $DB;
		$DB->Query('SELECT 1');
		Bitrix\Main\Application::getConnection()->query('SELECT 2');
	});
	expect($sql['total'])->toBe(2);
});

it('matches single reads of offer lists in a batch with one enum lookup', function () {
	$ids = array_keys(ChainProbe::offers(10));
	if (count($ids) < 2) {
		$this->markTestSkipped('Нужны хотя бы два предложения');
	}
	$links = ChainProbe::links($ids);
	$load = static function () use (&$links) {
		(new Chains())->attachChains($links, 1);
	};
	$load();
	$queries = ChainProbe::sql($load);
	$checked = 0;
	foreach ($ids as $id) {
		$expected = Chains::selectElementProperties($id, OFFERS_IBLOCK_ID);
		foreach ($expected as $code => $property) {
			$first = array_is_list($property) ? $property[0] : $property;
			if ($first['PROPERTY_TYPE'] === 'L' && empty($first['USER_TYPE'])) {
				expect($links[$id]['LINK']['CHAIN']['PROPERTIES'][$code])->toBe($property);
				$checked++;
			}
		}
	}
	if (!$checked) {
		$this->markTestSkipped('В предложениях нет заполненных списков');
	}
	expect($queries['enum'])->toBe(1);
});

it('loads distinct roots in batches and reuses all nodes after init', function (int $n, int $batches) {
	$ids = array_keys(ChainProbe::offers($n));
	if (count($ids) < $n) {
		$this->markTestSkipped("Нужно $n активных предложений");
	}
	$links = ChainProbe::links($ids);
	$builder = new Chains();
	$load = static function () use ($builder, &$links) {
		$builder->attachChains($links, 1);
	};
	$sql = ChainProbe::sql($load);
	expect($sql['fields'])->toBe($batches);
	$direct = new Chains();
	$direct->init(1);
	$ids[] = $ids[0];
	$read = static fn() => $direct->getChainsByIds($ids);
	expect(ChainProbe::sql($read)['fields'])->toBe($batches)
		->and(ChainProbe::sql($read)['total'])->toBe(0)
		->and($read())->toBe(array_map(static fn($id) => $links[$id]['LINK']['CHAIN'], $ids));
	foreach ($ids as $id) {
		expect((int)$links[$id]['LINK']['CHAIN']['ID'])->toBe($id);
	}
	$builder->init(3);
	expect(ChainProbe::sql($load)['total'])->toBe(0);
})->with([[99, 1], [100, 1], [101, 2]]);

it('reads only one batch before yielding the first row and preserves the tail', function () {
	$offers = array_values(ChainProbe::offers(2));
	if (count($offers) !== 2) {
		$this->markTestSkipped('Нужны два активных предложения');
	}
	$consumed = 0;
	$input = static function () use ($offers, &$consumed) {
		for ($i = 0; $i < 201; $i++) {
			$consumed++;
			yield $offers[$i % 2];
		}
	};
	$stream = Chains::withElementProperties($input(), false, new Chains(), 2);
	expect($consumed)->toBe(0);
	foreach ($stream as $index => $row) {
		expect($row['ID'])->toBe($offers[$index % 2]['ID'])
			->and($consumed)->toBe(min(201, 100 * (1 + intdiv($index, 100))));
	}
	expect($index)->toBe(200);
});

it('handles empty, disabled and invalid batches before querying', function () {
	$builder = new Chains();
	$stats = ChainProbe::sql(static function () use ($builder) {
		expect($builder->getChainsByIds([]))->toBe([])
			->and($builder->getChainsByIds([0, -1, '0']))->toBe([null, false, null]);
		foreach (['12x', '', PHP_INT_MAX . '0', 1.5, false, [], null] as $invalid) {
			expect(fn() => $builder->getChainsByIds([1, $invalid]))->toThrow(InvalidArgumentException::class);
		}
		$builder->init(0);
		expect($builder->getChainsByIds(['a' => 1, 42 => '2']))->toBe(['a' => null, 42 => null]);
	});
	expect($stats['total'])->toBe(0);
});

it('isolates interleaved generators on the same builder and releases their caches', function () {
	$rows = array_values(ChainProbe::offers(10));
	if (count($rows) < 2) {
		$this->markTestSkipped('Нужны хотя бы два предложения');
	}
	$builder = new Chains();
	$input = array_merge(...array_fill(0, 102, $rows));
	$open = static fn() => Chains::withElementProperties(array_slice($input, 0, 102), false, $builder, 1);
	$expected = iterator_to_array($open());
	$outer = $open();
	$first = ChainProbe::sql(fn() => $outer->current());
	$inner = ChainProbe::sql(fn() => expect(iterator_to_array($open()))->toBe($expected));
	$rest = ChainProbe::sql(fn() => expect(iterator_to_array($outer))->toBe($expected));
	foreach (['metadata', 'enum'] as $type) {
		expect($first[$type])->toBeGreaterThan(0)
			->and($inner[$type])->toBe($first[$type])
			->and($rest[$type])->toBe(0);
	}
	$abandoned = $open();
	$abandoned->current();
	unset($abandoned);
	expect(ChainProbe::sql(fn() => $open()->current())['metadata'])->toBe($first['metadata']);
});

it('preserves sparse keys, duplicates, missing links and non-link properties', function () {
	$ids = array_keys(ChainProbe::offers(2));
	expect($ids)->toHaveCount(2);
	$values = [$ids[1], $ids[0], $ids[1], 0, 2147483647];
	$input = [
		42 => [
			'MULTI' => array_map(static fn($id) => ['PROPERTY_TYPE' => 'E', 'VALUE' => (string)$id], $values),
			'TEXT'  => ['PROPERTY_TYPE' => 'S', 'VALUE' => '0'],
		],
		7  => ['SINGLE' => ['PROPERTY_TYPE' => 'E', 'VALUE' => $ids[0]]],
		15 => [],
	];
	$builder = new Chains();
	foreach ([0, 1, 2, 1] as $depth) {
		$single = new Chains();
		$single->init($depth);
		$expected = $actual = $input;
		foreach ($values as $index => $id) {
			$expected[42]['MULTI'][$index]['CHAIN'] = $single->getChains_r($id);
		}
		$expected[7]['SINGLE']['CHAIN'] = $single->getChains_r($ids[0]);
		$builder->attachChains($actual, $depth);
		expect($actual)->toBe($expected)
			->and($actual[42]['MULTI'][3]['CHAIN'])->toBeNull()
			->and($actual[42]['MULTI'][4]['CHAIN'])->toBe($depth ? false : null);
	}
	expect(ChainProbe::sql(fn() => $builder->getChains_r(2147483647))['total'])->toBe(0);
});
