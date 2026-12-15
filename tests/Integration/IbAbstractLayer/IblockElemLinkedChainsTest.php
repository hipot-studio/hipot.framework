<?php

declare(strict_types=1);

use Bitrix\Main\Loader;
use Hipot\IbAbstractLayer\IblockElemLinkedChains;
use Hipot\IbAbstractLayer\Types\IblockElementItem;
use Hipot\IbAbstractLayer\Types\IblockElementItemPropertyValue;
use Hipot\Types\Collection\Collection;

$fixtureElementIds = [];
$fixtureSectionId = 0;
$linkPropertyCode = '';

beforeAll(function () use (&$linkPropertyCode): void {
	Loader::requireModule('iblock');

	$property = CIBlockProperty::GetList(
		['ID' => 'ASC'],
		[
			'IBLOCK_ID' => OFFERS_IBLOCK_ID,
			'ACTIVE' => 'Y',
			'PROPERTY_TYPE' => 'E',
			'LINK_IBLOCK_ID' => CATALOG_IBLOCK_ID,
		]
	)->Fetch();

	expect($property)
		->not->toBeFalse('В инфоблоке предложений не найдено свойство привязки к каталогу.')
		->and($property['CODE'])->not->toBeEmpty();

	$linkPropertyCode = (string)$property['CODE'];
});

beforeEach(function () use (&$fixtureElementIds, &$fixtureSectionId, &$linkPropertyCode): void {
	$fixtureElementIds = [];
	$fixtureSectionId = 0;
	$fixtureSuffix = bin2hex(random_bytes(6));
	$section = new CIBlockSection();
	$element = new CIBlockElement();
	$sectionId = $section->Add([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'ACTIVE' => 'Y',
		'NAME' => "Linked chains section {$fixtureSuffix}",
		'CODE' => "linked-chains-section-{$fixtureSuffix}",
	]);

	expect($sectionId)->not->toBeFalse($section->LAST_ERROR);
	$fixtureSectionId = (int)$sectionId;

	$catalogElementId = $element->Add([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'IBLOCK_SECTION_ID' => $fixtureSectionId,
		'ACTIVE' => 'Y',
		'NAME' => "Linked chains product {$fixtureSuffix}",
		'CODE' => "linked-chains-product-{$fixtureSuffix}",
		'XML_ID' => "linked-chains-product-{$fixtureSuffix}",
	]);

	expect($catalogElementId)->not->toBeFalse($element->LAST_ERROR);
	$fixtureElementIds['catalog'] = (int)$catalogElementId;

	$offerElementId = $element->Add([
		'IBLOCK_ID' => OFFERS_IBLOCK_ID,
		'ACTIVE' => 'Y',
		'NAME' => "Linked chains offer {$fixtureSuffix}",
		'CODE' => "linked-chains-offer-{$fixtureSuffix}",
		'XML_ID' => "linked-chains-offer-{$fixtureSuffix}",
		'PROPERTY_VALUES' => [
			$linkPropertyCode => $fixtureElementIds['catalog'],
		],
	]);

	expect($offerElementId)->not->toBeFalse($element->LAST_ERROR);
	$fixtureElementIds['offer'] = (int)$offerElementId;
});

afterEach(function () use (&$fixtureElementIds, &$fixtureSectionId): void {
	foreach (array_reverse($fixtureElementIds) as $elementId) {
		CIBlockElement::Delete($elementId);
	}
	if ($fixtureSectionId > 0) {
		CIBlockSection::Delete($fixtureSectionId);
	}

	$fixtureElementIds = [];
	$fixtureSectionId = 0;
});

it('builds a linked element chain up to the initialized depth', function () use (&$fixtureElementIds, &$linkPropertyCode): void {
	$chainBuilder = new IblockElemLinkedChains();
	$chainBuilder->init(2);

	$offer = $chainBuilder->getChains_r($fixtureElementIds['offer'], ['XML_ID']);

	expect($offer)
		->toBeArray()
		->and($offer['PROPERTIES'][$linkPropertyCode]['CHAIN'])->not->toHaveKey('XML_ID')
		->and((int)$offer['ID'])->toBe($fixtureElementIds['offer'])
		->and((int)$offer['IBLOCK_ID'])->toBe(OFFERS_IBLOCK_ID)
		->and($offer['XML_ID'])->toStartWith('linked-chains-offer-')
		->and($offer['PROPERTIES'][$linkPropertyCode]['CHAIN'])->toBeArray()
		->and((int)$offer['PROPERTIES'][$linkPropertyCode]['CHAIN']['ID'])->toBe($fixtureElementIds['catalog'])
		->and((int)$offer['PROPERTIES'][$linkPropertyCode]['CHAIN']['IBLOCK_ID'])->toBe(CATALOG_IBLOCK_ID);
});

it('loads overlapping roots with extra fields only at the root and keeps input keys', function () use (&$fixtureElementIds, &$linkPropertyCode) {
	require_once dirname(__DIR__, 2) . '/Support/ChainProbe.php';
	$ids = [
		'product' => $fixtureElementIds['catalog'],
		12        => '00' . $fixtureElementIds['offer'],
		3         => $fixtureElementIds['offer'],
		'missing' => 2147483647,
		'empty'   => 0,
	];
	$builder = new IblockElemLinkedChains();
	foreach ([2, 1, 3] as $depth) {
		$builder->init($depth);
		$expected = [];
		foreach ($ids as $key => $id) {
			$single = new IblockElemLinkedChains();
			$single->init($depth);
			$expected[$key] = $single->getChains_r((int)$id, ['XML_ID']);
		}
		$read = static fn() => $builder->getChainsByIds($ids, ['XML_ID']);
		$actual = $read();
		expect($actual)->toBe($expected)
			->and($actual['missing'])->toBeFalse()
			->and($actual['empty'])->toBeNull()
			->and(ChainProbe::sql($read)['total'])->toBe(0);
		if ($depth > 1) {
			$child = $actual[12]['PROPERTIES'][$linkPropertyCode]['CHAIN'];
			expect((int)$child['ID'])->toBe($ids['product'])
				->and($child)->not->toHaveKey('XML_ID');
		}
	}
	expect($builder->getChainsByIds([$ids['product']])[0])->not->toHaveKey('XML_ID');
});

it('batches siblings and shares raw nodes without sharing root cycle boundaries', function () use (
	&$fixtureElementIds,
	&$fixtureSectionId,
): void {
	$code = 'BATCH_' . strtoupper(bin2hex(random_bytes(5)));
	$property = new CIBlockProperty();
	$propertyId = $property->Add([
		'IBLOCK_ID'      => CATALOG_IBLOCK_ID,
		'LINK_IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'PROPERTY_TYPE'  => 'E',
		'MULTIPLE'       => 'Y',
		'NAME'           => $code,
		'CODE'           => $code,
	]);
	expect($propertyId)->not->toBeFalse($property->LAST_ERROR);
	try {
		$element = new CIBlockElement();
		foreach (['shared', 'first', 'second'] as $key) {
			$id = $element->Add([
				'IBLOCK_ID'         => CATALOG_IBLOCK_ID,
				'IBLOCK_SECTION_ID' => $fixtureSectionId,
				'NAME'              => $code . $key,
				'CODE'              => $code . $key,
				'PROPERTY_VALUES'   => $key === 'shared' ? [] : [$code => [$fixtureElementIds['shared']]],
			]);
			expect($id)->not->toBeFalse($element->LAST_ERROR);
			$fixtureElementIds[$key] = (int)$id;
		}
		$first = $fixtureElementIds['first'];
		$second = $fixtureElementIds['second'];
		$shared = $fixtureElementIds['shared'];
		CIBlockElement::SetPropertyValuesEx($shared, CATALOG_IBLOCK_ID, [$code => [$first]]);
		CIBlockElement::SetPropertyValuesEx($fixtureElementIds['catalog'], CATALOG_IBLOCK_ID, [$code => [$first, $second]]);

		$builder = new IblockElemLinkedChains();
		global $DB;
		$previous = $DB->ShowSqlStat;
		$start = count($DB->arQueryDebug);
		$DB->ShowSqlStat = true;
		try {
			$fields = IblockElemLinkedChains::selectElementProperties(
				$fixtureElementIds['catalog'], CATALOG_IBLOCK_ID, obChainBuilder: $builder, selectChainsDepth: 3
			);
		} finally {
			$DB->ShowSqlStat = $previous;
		}
		$queries = array_filter(array_slice($DB->arQueryDebug, $start), static fn($query) =>
			(bool)preg_match('/\bBE\.NAME\b/i', $query->getSql())
		);
		expect($queries)->toHaveCount(2);
		$links = $fields[$code];
		$direct = new IblockElemLinkedChains();
		$direct->init(3);
		expect($direct->getChainsByIds([$first, $second, $first]))
			->toBe([$links[0]['CHAIN'], $links[1]['CHAIN'], $links[0]['CHAIN']]);
		expect(array_map('intval', array_column($links, 'VALUE')))->toBe([$first, $second]);
		$left = $links[0]['CHAIN']['PROPERTIES'][$code][0]['CHAIN'];
		$right = $links[1]['CHAIN']['PROPERTIES'][$code][0]['CHAIN'];
		expect((int)$left['ID'])->toBe($shared)
			->and((int)$right['ID'])->toBe($shared)
			->and($left['PROPERTIES'][$code][0]['CHAIN'])->toBeNull()
			->and((int)$right['PROPERTIES'][$code][0]['CHAIN']['ID'])->toBe($first)
			->and($right['PROPERTIES'][$code][0]['CHAIN']['PROPERTIES'][$code][0]['CHAIN'])->toBeNull();

		$builder->init(1);
		$short = $builder->getChains_r($first);
		expect($short['PROPERTIES'][$code][0]['CHAIN'])->toBeNull();
		require_once dirname(__DIR__, 2) . '/Support/ChainProbe.php';
		$roots = [
			['ID' => $fixtureElementIds['catalog'], 'IBLOCK_ID' => CATALOG_IBLOCK_ID],
			['ID' => $first, 'IBLOCK_ID' => CATALOG_IBLOCK_ID],
		];
		$read = static fn() => iterator_to_array(IblockElemLinkedChains::withElementProperties(
			$roots, false, new IblockElemLinkedChains(), 2
		));
		$read();
		$stats = ChainProbe::sql($read);
		expect($stats['fields'])->toBe(1)
			->and($stats['metadata'])->toBe(1);
		$builder->init(2);
		$extended = $builder->getChains_r($first, ['CODE']);
		expect($extended['CODE'])->toBe($code . 'first')
			->and((int)$extended['PROPERTIES'][$code][0]['CHAIN']['ID'])->toBe($shared);
	} finally {
		CIBlockProperty::Delete($propertyId);
	}
});

it('stops building a chain when the initialized depth is zero', function () use (&$fixtureElementIds): void {
	$chainBuilder = new IblockElemLinkedChains();
	$chainBuilder->init(0);

	expect($chainBuilder->getChains_r($fixtureElementIds['offer']))->toBeNull();
});

it('reuses missing nodes and keeps root selections separate at the same depth', function () use (&$fixtureElementIds): void {
	$builder = new IblockElemLinkedChains();
	$id = $fixtureElementIds['offer'];
	$builder->init(1);
	expect($builder->getChains_r($id))->not->toHaveKey('XML_ID');
	$builder->init(1);
	expect($builder->getChains_r($id, ['XML_ID'])['XML_ID'])->toStartWith('linked-chains-offer-');
	$builder->init(1);
	expect($builder->getChains_r(2147483647))->toBeFalse();
	global $DB;
	$previous = $DB->ShowSqlStat;
	$start = count($DB->arQueryDebug);
	$DB->ShowSqlStat = true;
	try {
		$builder->init(1);
		expect($builder->getChains_r(2147483647))->toBeFalse();
		$builder->init(1);
		expect($builder->getChains_r($id))->not->toHaveKey('XML_ID');
		expect($DB->arQueryDebug)->toHaveCount($start);
	} finally {
		$DB->ShowSqlStat = $previous;
	}
});

it('converts a chain array to an abstract-layer element object', function () use (&$fixtureElementIds): void {
	$item = IblockElemLinkedChains::chainArrayToChainObject([
		'ID' => $fixtureElementIds['catalog'],
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'NAME' => 'Converted product',
	]);

	expect($item)
		->toBeInstanceOf(IblockElementItem::class)
		->and((int)$item->ID)->toBe($fixtureElementIds['catalog'])
		->and((int)$item->IBLOCK_ID)->toBe(CATALOG_IBLOCK_ID)
		->and($item->NAME)->toBe('Converted product');
});

it('returns linked offers as abstract-layer objects', function () use (&$fixtureElementIds, &$linkPropertyCode): void {
	$items = IblockElemLinkedChains::getList(
		['ID' => 'ASC'],
		['IBLOCK_ID' => OFFERS_IBLOCK_ID, 'ID' => $fixtureElementIds['offer']],
		false,
		false,
		['NAME', 'XML_ID'],
	);

	expect($items)
		->toBeInstanceOf(Collection::class)
		->toHaveCount(1);

	/** @var IblockElementItem $offer */
	$offer = $items[0];
	$linkProperty = $offer->PROPERTIES->{$linkPropertyCode};

	expect($offer)
		->toBeInstanceOf(IblockElementItem::class)
		->and((int)$offer->ID)->toBe($fixtureElementIds['offer'])
		->and((int)$offer->IBLOCK_ID)->toBe(OFFERS_IBLOCK_ID)
		->and($linkProperty)->toBeInstanceOf(IblockElementItemPropertyValue::class)
		->and((int)$linkProperty->VALUE)->toBe($fixtureElementIds['catalog'])
		->and($linkProperty->CHAIN)->toBeInstanceOf(IblockElementItem::class)
		->and((int)$linkProperty->CHAIN->ID)->toBe($fixtureElementIds['catalog'])
		->and((int)$linkProperty->CHAIN->IBLOCK_ID)->toBe(CATALOG_IBLOCK_ID);
});

it('keeps mixed iblock order and converts hydrated chains without SQL', function () use (&$fixtureElementIds, &$linkPropertyCode) {
	require_once dirname(__DIR__, 2) . '/Support/ChainProbe.php';
	$offer = ['ID' => $fixtureElementIds['offer'], 'IBLOCK_ID' => OFFERS_IBLOCK_ID];
	$product = ['ID' => $fixtureElementIds['catalog'], 'IBLOCK_ID' => CATALOG_IBLOCK_ID];
	$rows = iterator_to_array(IblockElemLinkedChains::withElementProperties(
		[$offer, $product, $offer], false, new IblockElemLinkedChains(), 1
	));
	expect(array_column($rows, 'ID'))->toBe([$offer['ID'], $product['ID'], $offer['ID']])
		->and($rows[0])->toBe($rows[2]);
	$sql = ChainProbe::sql(static function () use ($rows, $linkPropertyCode, $product) {
		$item = IblockElemLinkedChains::chainArrayToChainObject($rows[0]);
		expect((int)$item->PROPERTIES->{$linkPropertyCode}->CHAIN->ID)->toBe($product['ID']);
	});
	expect($sql['total'])->toBe(0);
});

it('returns the native element count for an empty group-by array', function () use (&$fixtureElementIds): void {
	$count = IblockElemLinkedChains::getList(
		[],
		['IBLOCK_ID' => OFFERS_IBLOCK_ID, 'ID' => $fixtureElementIds['offer']],
		[],
	);

	expect($count)->toBe('1');
});
