<?php

declare(strict_types=1);

use Bitrix\Main\Loader;
use Hipot\BitrixUtils\Iblock;
use Hipot\Services\ReferenceDataCache;
use Bitrix\Iblock\PropertyIndex\Manager;
use Bitrix\Catalog\Product\Sku;
use Hipot\Types\UpdateResult;

$fixtureElementIds = [];
$fixtureSectionIds = [];
$fixturePropertyIds = [];

beforeAll(function (): void {
	Loader::requireModule('iblock');
});

beforeEach(function () use (&$fixtureElementIds, &$fixtureSectionIds, &$fixturePropertyIds): void {
	$fixtureElementIds = [];
	$fixtureSectionIds = [];
	$fixturePropertyIds = [];
});

afterEach(function () use (&$fixtureElementIds, &$fixtureSectionIds, &$fixturePropertyIds): void {
	foreach (array_reverse($fixtureElementIds) as $elementId) {
		CIBlockElement::Delete($elementId);
	}
	foreach (array_reverse($fixturePropertyIds) as $propertyId) {
		CIBlockProperty::Delete($propertyId);
	}
	foreach (array_reverse($fixtureSectionIds) as $sectionId) {
		CIBlockSection::Delete($sectionId);
	}

	$fixtureElementIds = [];
	$fixtureSectionIds = [];
	$fixturePropertyIds = [];
});

it('matches individual property rows for a batch including files and repeated IDs', function (): void {
	$items = Iblock::selectElementsByFilterArray(
		['ID' => 'ASC'],
		['IBLOCK_ID' => CATALOG_IBLOCK_ID, '!PROPERTY_MORE_PHOTO' => false],
		arNavParams: ['nTopCount' => 3],
		SelectAllProps: true,
		OnlyPropsValue: false,
		returnOneIfOnlyOneSelected: false,
	);
	expect($items)->toHaveCount(3);
	$items[] = $items[0];
	$values = iterator_to_array(Iblock::withElementProperties($items, true), false);
	expect(array_column($values, 'ID'))->toBe(array_column($items, 'ID'));
	foreach ($items as $index => $item) {
		$expected = Iblock::selectElementProperties($item['ID'], CATALOG_IBLOCK_ID);
		expect($values[$index]['PROPERTIES'])->toEqual(Iblock::selectElementProperties($item['ID'], CATALOG_IBLOCK_ID, true));
		foreach ($expected as $code => $property) {
			expect($item['PROPERTIES'][$code])->toBe($property);
		}
		expect($item['PROPERTIES'])->toHaveCount(count($expected));
	}
});

it('preserves raw values, descriptions, enum IDs and inactive properties across batches', function () use (
	&$fixtureElementIds,
	&$fixturePropertyIds,
	&$fixtureSectionIds,
): void {
	$suffix = strtoupper(bin2hex(random_bytes(5)));
	$section = Iblock::addSectionToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'NAME'      => "Batch $suffix",
		'CODE'      => "batch-$suffix",
	]);
	expect($section->STATUS)->toBe(UpdateResult::STATUS_OK);
	$fixtureSectionIds[] = (int)$section->RESULT;
	$ids = [];
	$rows = [];
	$property = new CIBlockProperty();
	foreach (['TEXT' => 'S', 'ENUM' => 'L', 'CHOICES' => 'L', 'HTML' => 'S', 'HIDDEN' => 'S'] as $name => $type) {
		$id = $property->Add([
			'IBLOCK_ID'        => CATALOG_IBLOCK_ID,
			'NAME'             => $name . $suffix,
			'CODE'             => $name . $suffix,
			'PROPERTY_TYPE'    => $type,
			'MULTIPLE'         => in_array($name, ['TEXT', 'CHOICES'], true) ? 'Y' : 'N',
			'USER_TYPE'        => $name === 'HTML' ? 'HTML' : '',
			'WITH_DESCRIPTION' => 'Y',
		]);
		expect($id)->not->toBeFalse($property->LAST_ERROR);
		$fixturePropertyIds[] = (int)$id;
		$ids[$name] = (int)$id;
	}
	$enum = CIBlockPropertyEnum::Add(['PROPERTY_ID' => $ids['ENUM'], 'VALUE' => 'Label & text']);
	expect($enum)->toBeTruthy();
	$choices = [];
	foreach (['Z', 'A'] as $label) {
		$choices[] = CIBlockPropertyEnum::Add(['PROPERTY_ID' => $ids['CHOICES'], 'VALUE' => $label]);
	}
	$element = new CIBlockElement();
	foreach ([0, 1] as $index) {
		$id = $element->Add([
			'IBLOCK_ID'         => CATALOG_IBLOCK_ID,
			'IBLOCK_SECTION_ID' => $fixtureSectionIds[0],
			'NAME'              => "Batch $suffix $index",
			'CODE'              => "batch-$suffix-$index",
			'PROPERTY_VALUES'   => $index ? [] : [
				$ids['TEXT']    => [
					['VALUE' => '0', 'DESCRIPTION' => 'zero'],
					['VALUE' => '<a>&', 'DESCRIPTION' => 'raw & text'],
				],
				$ids['ENUM']    => $enum,
				$ids['CHOICES'] => $choices,
				$ids['HTML']    => ['VALUE' => ['TYPE' => 'HTML', 'TEXT' => '<b>test</b>']],
				$ids['HIDDEN']  => 'hidden',
			],
		]);
		expect($id)->not->toBeFalse($element->LAST_ERROR);
		$fixtureElementIds[] = (int)$id;
		$rows[] = ['ID' => $id, 'IBLOCK_ID' => CATALOG_IBLOCK_ID];
	}
	expect($property->Update($ids['HIDDEN'], ['ACTIVE' => 'N']))->toBeTrue();
	$expected = Iblock::selectElementProperties($rows[0]['ID'], CATALOG_IBLOCK_ID);
	expect($expected)->toHaveKeys(['TEXT' . $suffix, 'ENUM' . $suffix, 'CHOICES' . $suffix, 'HTML' . $suffix, 'HIDDEN' . $suffix]);
	$input = array_merge($rows, array_fill(0, 99, $rows[0]));
	require_once dirname(__DIR__, 2) . '/Support/ChainProbe.php';
	$measure = static fn(array $items) => ChainProbe::sql(
		static fn() => iterator_to_array(Iblock::withElementProperties($items))
	);
	$measure($rows); // Прогрев кешей ядра после изменения свойств.
	$singleBatch = $measure($rows);
	$twoBatches = $measure(array_merge(...array_fill(0, 51, $rows)));
	expect($singleBatch['metadata'])->toBeGreaterThan(0)
		->and($singleBatch['enum'])->toBe(1)
		->and($twoBatches['metadata'])->toBe($singleBatch['metadata'])
		->and($twoBatches['enum'])->toBe($singleBatch['enum']);
	$connection = \Bitrix\Main\Application::getConnection();
	$tracker = $connection->startTracker(true);
	try {
		$batch = iterator_to_array(Iblock::withElementProperties($input));
	} finally {
		$connection->stopTracker();
	}
	$individual = array_filter($tracker->getQueries(), static fn($query) =>
		(bool)preg_match('/BEP\.ID as PROPERTY_VALUE_ID/i', $query->getSql())
	);
	expect(count($individual))->toBeLessThanOrEqual(1)
		->and($batch)->toHaveCount(101)
		->and($batch[0]['PROPERTIES'])->toBe($expected)
		->and($batch[100]['PROPERTIES'])->toBe($expected)
		->and($batch[1]['PROPERTIES'])->toEqual(Iblock::selectElementProperties($rows[1]['ID'], CATALOG_IBLOCK_ID));

	// Число запросов не зависит от количества разных вариантов внутри пакета.
	CIBlockElement::SetPropertyValuesEx($rows[1]['ID'], CATALOG_IBLOCK_ID, [$ids['ENUM'] => $enum]);
	expect($measure($rows)['enum'])->toBe($singleBatch['enum']);
	$other = CIBlockPropertyEnum::Add(['PROPERTY_ID' => $ids['ENUM'], 'VALUE' => 'Another']);
	expect($other)->toBeTruthy();
	CIBlockElement::SetPropertyValuesEx($rows[1]['ID'], CATALOG_IBLOCK_ID, [$ids['ENUM'] => $other]);
	$distinct = $measure($rows);
	expect($distinct['enum'])->toBe(1)
		->and($distinct['total'])->toBe($singleBatch['total']);
	$full = iterator_to_array(Iblock::withElementProperties($rows));
	$short = iterator_to_array(Iblock::withElementProperties($rows, true));
	foreach ($rows as $index => $row) {
		$reference = Iblock::selectElementProperties($row['ID'], CATALOG_IBLOCK_ID);
		expect($full[$index]['PROPERTIES'])->toBe($reference)
			->and($short[$index]['PROPERTIES'])->toBe(Iblock::selectElementProperties($row['ID'], CATALOG_IBLOCK_ID, true));
	}

	$many = [];
	foreach (range(1, 25) as $number) {
		$choice = CIBlockPropertyEnum::Add([
			'PROPERTY_ID' => $ids['CHOICES'],
			'VALUE'       => "Choice & $number",
			'SORT'        => 100 - $number,
			'XML_ID'      => "choice-$number",
		]);
		expect($choice)->toBeTruthy();
		$many[] = ['VALUE' => $choice, 'DESCRIPTION' => "Description $number"];
	}
	CIBlockElement::SetPropertyValuesEx($rows[1]['ID'], CATALOG_IBLOCK_ID, [$ids['CHOICES'] => $many]);
	$loaded = iterator_to_array(Iblock::withElementProperties($rows));
	// Второй пакет добавляет новые варианты, третий повторяет их.
	$firstPage = array_fill(0, 50, [$rows[0], ['ID' => 2147483647, 'IBLOCK_ID' => CATALOG_IBLOCK_ID]]);
	$mixed = array_merge(...$firstPage, ...array_fill(0, 51, $rows));
	$incremental = iterator_to_array(Iblock::withElementProperties($mixed));
	expect($incremental[101])->toBe($loaded[1])
		->and($incremental[201])->toBe($loaded[1])
		->and($measure($mixed)['enum'])->toBe(2);
	expect($loaded[1]['PROPERTIES']['CHOICES' . $suffix])->toHaveCount(25)
		->and($loaded[1]['PROPERTIES'])->toBe(Iblock::selectElementProperties($rows[1]['ID'], CATALOG_IBLOCK_ID))
		->and($measure($rows)['enum'])->toBe(1);
});

it('creates updates finds and selects a catalog element', function () use (&$fixtureElementIds, &$fixtureSectionIds): void {
	$suffix = bin2hex(random_bytes(6));
	$sectionCode = "iblock-test-section-{$suffix}";
	$elementCode = "iblock-test-element-{$suffix}";
	$elementXmlId = "iblock-test-xml-{$suffix}";
	$elementName = "Iblock O'Reilly element {$suffix}";
	$updatedName = "Updated Iblock element {$suffix}";

	$sectionResult = Iblock::addSectionToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'ACTIVE' => 'Y',
		'NAME' => "Iblock test section {$suffix}",
		'CODE' => $sectionCode,
	]);

	expect($sectionResult)
		->toBeInstanceOf(UpdateResult::class)
		->and($sectionResult->STATUS)->toBe(UpdateResult::STATUS_OK);
	$fixtureSectionIds[] = (int)$sectionResult->RESULT;

	$elementResult = Iblock::addElementToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'IBLOCK_SECTION_ID' => $fixtureSectionIds[0],
		'ACTIVE' => 'Y',
		'NAME' => $elementName,
		'CODE' => $elementCode,
		'XML_ID' => $elementXmlId,
	]);

	expect($elementResult)
		->toBeInstanceOf(UpdateResult::class)
		->and($elementResult->STATUS)->toBe(UpdateResult::STATUS_OK);
	$fixtureElementIds[] = (int)$elementResult->RESULT;
	$elementId = $fixtureElementIds[0];

	expect(Iblock::checkElementExistsByNameOrCode($elementName, CATALOG_IBLOCK_ID))
		->toBe($elementId)
		->and(Iblock::checkElementExistsByNameOrCode($elementCode, CATALOG_IBLOCK_ID, 'code'))->toBe($elementId)
		->and(Iblock::checkExistsByNameOrCode($elementXmlId, CATALOG_IBLOCK_ID, 'xml_id'))->toBe($elementId)
		->and(Iblock::getElementIblockId($elementId))->toBe(CATALOG_IBLOCK_ID);

	$updateResult = Iblock::updateElementToDb($elementId, ['NAME' => $updatedName]);

	expect($updateResult)
		->toBeInstanceOf(UpdateResult::class)
		->and($updateResult->STATUS)->toBe(UpdateResult::STATUS_OK)
		->and((int)$updateResult->RESULT)->toBe($elementId)
		->and(Iblock::checkElementExistsByNameOrCode($updatedName, CATALOG_IBLOCK_ID))->toBe($elementId)
		->and(Iblock::checkElementExistsByNameOrCode($elementName, CATALOG_IBLOCK_ID))->toBeFalse();

	$selected = Iblock::selectElementsByFilterArray(
		['ID' => 'ASC'],
		['IBLOCK_ID' => CATALOG_IBLOCK_ID, 'ID' => $elementId],
		false,
		false,
		['NAME', 'CODE', 'XML_ID'],
	);

	expect((int)$selected['ID'])
		->toBe($elementId)
		->and((int)$selected['IBLOCK_ID'])->toBe(CATALOG_IBLOCK_ID)
		->and($selected['NAME'])->toBe($updatedName)
		->and($selected['CODE'])->toBe($elementCode)
		->and($selected['XML_ID'])->toBe($elementXmlId)
		->and(Iblock::checkExistsByNameOrCode($elementName, CATALOG_IBLOCK_ID, 'unknown'))->toBeFalse();
});

it('creates updates and selects a catalog section tree', function () use (&$fixtureElementIds, &$fixtureSectionIds): void {
	$suffix = bin2hex(random_bytes(6));
	$parentCode = "iblock-test-parent-{$suffix}";
	$childCode = "iblock-test-child-{$suffix}";

	$parentResult = Iblock::addSectionToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'ACTIVE' => 'Y',
		'NAME' => "Iblock parent {$suffix}",
		'CODE' => $parentCode,
	]);
	expect($parentResult->STATUS)->toBe(UpdateResult::STATUS_OK);
	$fixtureSectionIds[] = (int)$parentResult->RESULT;

	$childResult = Iblock::addSectionToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'IBLOCK_SECTION_ID' => $fixtureSectionIds[0],
		'ACTIVE' => 'Y',
		'NAME' => "Iblock child {$suffix}",
		'CODE' => $childCode,
	]);
	expect($childResult->STATUS)->toBe(UpdateResult::STATUS_OK);
	$fixtureSectionIds[] = (int)$childResult->RESULT;
	$childId = $fixtureSectionIds[1];
	$updatedChildName = "Updated Iblock child {$suffix}";

	$updateResult = Iblock::updateSectionToDb($childId, ['NAME' => $updatedChildName]);
	$selected = Iblock::selectSectionsByFilterArray(
		['ID' => 'ASC'],
		['IBLOCK_ID' => CATALOG_IBLOCK_ID, 'ID' => $childId],
		false,
		['NAME', 'CODE'],
	);
	$descendants = Iblock::selectSubsectionByParentSection(
		['IBLOCK_ID' => CATALOG_IBLOCK_ID, 'ID' => $fixtureSectionIds[0]],
		['ID', 'NAME'],
	);
	$elementResult = Iblock::addElementToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'IBLOCK_SECTION_ID' => $childId,
		'ACTIVE' => 'Y',
		'NAME' => "Iblock section path element {$suffix}",
		'CODE' => "iblock-section-path-element-{$suffix}",
	]);
	$fixtureElementIds[] = (int)$elementResult->RESULT;
	$elementSections = Iblock::getElementSections($fixtureElementIds[0]);
	$elementSectionPaths = Iblock::getElementSectionPaths($fixtureElementIds[0]);

	expect($updateResult->STATUS)
		->toBe(UpdateResult::STATUS_OK)
		->and((int)$selected['ID'])->toBe($childId)
		->and((int)$selected['IBLOCK_ID'])->toBe(CATALOG_IBLOCK_ID)
		->and($selected['NAME'])->toBe($updatedChildName)
		->and($selected['CODE'])->toBe($childCode)
		->and(Iblock::checkSectionExistsByNameOrCode($childCode, CATALOG_IBLOCK_ID, 'code'))->toBe($childId)
		->and($descendants)->toHaveCount(1)
		->and((int)$descendants[0]['ID'])->toBe($childId)
		->and($elementSections)->toHaveCount(1)
		->and($elementSections[0]['ID'])->toBe($childId)
		->and($elementSectionPaths)->toBe([[$fixtureSectionIds[0], $childId]]);
});

it('looks up iblock metadata and properties by symbolic code', function (): void {
	$source = CIBlock::GetByID(CATALOG_IBLOCK_ID)->Fetch();
	$info = Iblock::getInfoByCode((string)$source['CODE'], (string)$source['IBLOCK_TYPE_ID']);
	$properties = Iblock::getPropertiesByCode(CATALOG_IBLOCK_ID, false);

	expect($info)->not->toBeNull()
		->and($info['ID'])->toBe(CATALOG_IBLOCK_ID)
		->and(Iblock::getIdByCode((string)$source['CODE'], (string)$source['IBLOCK_TYPE_ID']))
		->toBe(CATALOG_IBLOCK_ID);

	foreach ($properties as $code => $property) {
		expect($code)->not->toBe('')
			->and($property['CODE'])->toBe($code)
			->and($property['IBLOCK_ID'])->toBe(CATALOG_IBLOCK_ID);
	}
});

it('sets and clears a list property by enum XML_ID', function () use (&$fixtureElementIds, &$fixtureSectionIds, &$fixturePropertyIds): void {
	$suffix = strtoupper(bin2hex(random_bytes(6)));
	$propertyCode = "TEST_ENUM_{$suffix}";
	$xmlId = "VALUE_{$suffix}";
	$sectionResult = Iblock::addSectionToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'ACTIVE' => 'Y',
		'NAME' => "Enum property section {$suffix}",
		'CODE' => strtolower("enum-property-section-{$suffix}"),
	]);
	expect($sectionResult->STATUS)->toBe(UpdateResult::STATUS_OK);
	$fixtureSectionIds[] = (int)$sectionResult->RESULT;

	$property = new CIBlockProperty();
	$propertyId = (int)$property->Add([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'ACTIVE' => 'Y',
		'NAME' => "Test enum {$suffix}",
		'CODE' => $propertyCode,
		'PROPERTY_TYPE' => 'L',
		'MULTIPLE' => 'N',
	]);
	expect($propertyId)->toBeGreaterThan(0);
	$fixturePropertyIds[] = $propertyId;

	$enumId = (int)CIBlockPropertyEnum::Add([
		'PROPERTY_ID' => $propertyId,
		'VALUE' => "Value {$suffix}",
		'XML_ID' => $xmlId,
	]);
	expect($enumId)->toBeGreaterThan(0);

	$elementResult = Iblock::addElementToDb([
		'IBLOCK_ID' => CATALOG_IBLOCK_ID,
		'IBLOCK_SECTION_ID' => $fixtureSectionIds[0],
		'ACTIVE' => 'Y',
		'NAME' => "Enum property element {$suffix}",
		'CODE' => strtolower("enum-property-element-{$suffix}"),
	]);
	$elementId = (int)$elementResult->RESULT;
	$fixtureElementIds[] = $elementId;

	$setResult = Iblock::setEnumPropertyByXmlId($elementId, CATALOG_IBLOCK_ID, $propertyCode, $xmlId);
	$stored = CIBlockElement::GetProperty(
		CATALOG_IBLOCK_ID,
		$elementId,
		['sort' => 'asc'],
		['CODE' => $propertyCode],
	)->Fetch();

	expect($setResult->isSuccess())->toBeTrue()
		->and($setResult->getData()['enumId'])->toBe($enumId)
		->and((int)$stored['VALUE'])->toBe($enumId)
		->and($stored['VALUE_XML_ID'])->toBe($xmlId);

	$clearResult = Iblock::setEnumPropertyByXmlId($elementId, CATALOG_IBLOCK_ID, $propertyCode, null);
	$cleared = CIBlockElement::GetProperty(
		CATALOG_IBLOCK_ID,
		$elementId,
		['sort' => 'asc'],
		['CODE' => $propertyCode],
	)->Fetch();

	expect($clearResult->isSuccess())->toBeTrue()
		->and($clearResult->getData()['enumId'])->toBeNull()
		->and($cleared === false || empty($cleared['VALUE']))->toBeTrue();
});

it('returns the same offer from the find-or-create helper', function () use (&$fixtureElementIds): void {
	$name = 'Iblock helper ' . bin2hex(random_bytes(6));

	$firstId = Iblock::addToHelperAndReturnElementId($name, OFFERS_IBLOCK_ID);
	expect($firstId)->toBeInt()->toBeGreaterThan(0);
	$fixtureElementIds[] = $firstId;

	$secondId = Iblock::addToHelperAndReturnElementId($name, OFFERS_IBLOCK_ID);

	expect($secondId)
		->toBe($firstId)
		->and(Iblock::checkElementExistsByNameOrCode($name, OFFERS_IBLOCK_ID))->toBe($firstId);

	expect(Iblock::updateElementToDb($firstId, ['NAME' => $name . ' changed'])->STATUS)->toBe(UpdateResult::STATUS_OK);
	$replacement = Iblock::addToHelperAndReturnElementId($name, OFFERS_IBLOCK_ID);
	expect($replacement)->toBeInt()->toBeGreaterThan(0);
	if ($replacement !== $firstId) {
		$fixtureElementIds[] = $replacement;
	}
	expect($replacement)->not->toBe($firstId);
});

it('invalidates enum lookups by label and XML after direct changes', function () use (&$fixturePropertyIds) {
	$code = 'LOCAL_' . strtoupper(bin2hex(random_bytes(5)));
	$property = new CIBlockProperty();
	$id = $property->Add([
		'IBLOCK_ID'     => CATALOG_IBLOCK_ID,
		'CODE'          => $code,
		'NAME'          => $code,
		'PROPERTY_TYPE' => 'L',
	]);
	expect($id)->toBeTruthy();
	$fixturePropertyIds[] = $id;
	$old = Iblock::checkExistsEnumByVal($code, CATALOG_IBLOCK_ID, 'Label');
	expect($old)->toBeGreaterThan(0);
	$xml = Iblock::getEnumXmlIdById(CATALOG_IBLOCK_ID, $old, $code);
	expect($xml)->not->toBeEmpty();
	CIBlockPropertyEnum::Delete($old);
	Iblock::clearPropertyEnumCache();
	expect(Iblock::getEnumIdByXmlId(CATALOG_IBLOCK_ID, $xml, $code))->toBeNull();
	$new = Iblock::checkExistsEnumByVal($code, CATALOG_IBLOCK_ID, 'Label');
	expect($new)->toBeGreaterThan(0)->not->toBe($old);
	CIBlockPropertyEnum::Delete($new);
	ReferenceDataCache::clearProperty(CATALOG_IBLOCK_ID, $code);
	expect(Iblock::checkExistsEnumByVal($code, CATALOG_IBLOCK_ID, 'Label'))->not->toBe($new);
});

it('balances nested updates and manual pairs even when an inner callback fails', function () {
	Loader::requireModule('catalog');
	$tags = new ReflectionProperty(CIBlock::class, 'disabledCacheTag');
	$before = $tags->getValue();
	$failure = new RuntimeException('inner');
	$value = Iblock::withMultipleElemsUpdate(CATALOG_IBLOCK_ID, static function () use ($tags, $failure) {
		Iblock::startMultipleElemsUpdate(CATALOG_IBLOCK_ID);
		Iblock::endMultipleElemsUpdate(CATALOG_IBLOCK_ID);
		expect($tags->getValue())->toHaveKey(CATALOG_IBLOCK_ID);
		try {
			Iblock::withMultipleElemsUpdate(OFFERS_IBLOCK_ID, static function () use ($tags, $failure) {
				expect($tags->getValue())->toHaveKeys([CATALOG_IBLOCK_ID, OFFERS_IBLOCK_ID]);
				throw $failure;
			});
		} catch (RuntimeException $caught) {
			expect($caught)->toBe($failure);
		}
		expect(Manager::usedDeferredIndexing())->toBeTrue()
			->and(Sku::usedDeferredCalculation())->toBeTrue()
			->and($tags->getValue())->not->toHaveKey(OFFERS_IBLOCK_ID);
		return 42;
	});
	expect($value)->toBe(42)
		->and($tags->getValue())->toBe($before)
		->and(Manager::usedDeferredIndexing())->toBeFalse()
		->and(Sku::usedDeferredCalculation())->toBeFalse();
});

it('preserves externally deferred work after a failed outer callback', function () {
	Loader::requireModule('catalog');
	Manager::enableDeferredIndexing();
	Sku::enableDeferredCalculation();
	try {
		expect(fn() => Iblock::withMultipleElemsUpdate(CATALOG_IBLOCK_ID, fn() => throw new Error('stop')))
			->toThrow(Error::class, 'stop');
		expect(Manager::usedDeferredIndexing())->toBeTrue()
			->and(Sku::usedDeferredCalculation())->toBeTrue();
	} finally {
		Sku::disableDeferredCalculation();
		Manager::disableDeferredIndexing();
	}
	expect(Manager::usedDeferredIndexing())->toBeFalse()
		->and(Sku::usedDeferredCalculation())->toBeFalse();
});

it('invalidates only affected local entries through registered iblock events', function () {
	$eventManager = new class {
		public array $handlers = [];

		public function addEventHandlerCompatible(string $module, string $event, callable $handler): void
		{
			$this->handlers[$module][$event] = $handler;
		}
	};
	require dirname(__DIR__, 3) . '/src/lib/handlers/iblock_properties.php';
	$events = $eventManager->handlers['iblock'];
	$first = ReferenceDataCache::forIblock(10101);
	$second = ReferenceDataCache::forIblock(10102);
	try {
		$first->properties = $second->properties = ['cached'];
		$events['OnAfterIBlockPropertyUpdate'](['IBLOCK_ID' => 10101]);
		expect($first->properties)->toBe([])->and($second->properties)->toBe(['cached']);
		$first->rememberElement('old', 101);
		$second->rememberElement('other', 102);
		$events['OnAfterIBlockElementUpdate'](['ID' => 101]);
		expect($first->elementId('old'))->toBeNull()->and($second->elementId('other'))->toBe(102);
		$events['OnAfterIBlockElementDelete'](['ID' => 102]);
		expect($second->elementId('other'))->toBeNull();
	} finally {
		ReferenceDataCache::clear();
	}
});

it('partitions price permissions by current groups and resets them separately', function () {
	$previous = $GLOBALS['USER'];
	$cache = ReferenceDataCache::forIblock(CATALOG_IBLOCK_ID);
	ReferenceDataCache::clearUserContext();
	try {
		$GLOBALS['USER'] = new class extends CUser {
			public array $groups = [2];

			public function GetUserGroupArray(): array
			{
				return $this->groups;
			}
		};
		$read = static fn(int $value) => $cache->prices(['BASE'], static fn() => [$value]);
		expect($read(1))->toBe([1])->and($read(2))->toBe([1]);
		$GLOBALS['USER']->groups = [2, 3];
		expect($read(2))->toBe([2]);
		ReferenceDataCache::clearUserContext();
		expect($read(3))->toBe([3]);
	} finally {
		$GLOBALS['USER'] = $previous;
		ReferenceDataCache::clearUserContext();
	}
});

it('toggles iblock tag-cache clearing idempotently', function (): void {
	$wasEnabled = CIBlock::isEnabledClearTagCache();

	try {
		expect(Iblock::disableIblockCacheClear())
			->toBeTrue()
			->and(CIBlock::isEnabledClearTagCache())->toBeFalse()
			->and(Iblock::disableIblockCacheClear())->toBeTrue()
			->and(Iblock::enableIblockCacheClear())->toBeTrue()
			->and(CIBlock::isEnabledClearTagCache())->toBeTrue()
			->and(Iblock::enableIblockCacheClear())->toBeTrue();
	} finally {
		$wasEnabled ? Iblock::enableIblockCacheClear() : Iblock::disableIblockCacheClear();
	}
});

it('returns update errors for non-positive element and section IDs', function (): void {
	expect(Iblock::updateElementToDb(0)->STATUS)->toBe(UpdateResult::STATUS_ERROR)
		->and(Iblock::updateSectionToDb(0)->STATUS)->toBe(UpdateResult::STATUS_ERROR);
});
