<?php

declare(strict_types=1);

use Bitrix\Highloadblock\HighloadBlockLangTable;
use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Loader;
use Bitrix\Main\UserFieldTable;
use Hipot\BitrixUtils\HiBlock;
use Hipot\BitrixUtils\HiBlockApps;
use Hipot\BitrixUtils\PhpCacher;
use Hipot\Components\HiblockList;

$fixtureHiBlockId = 0;

beforeAll(function (): void {
	Loader::requireModule('highloadblock');
});

beforeEach(function () use (&$fixtureHiBlockId): void {
	$fixtureHiBlockId = 0;
});

afterEach(function () use (&$fixtureHiBlockId): void {
	if ($fixtureHiBlockId <= 0) {
		return;
	}

	$fields = UserFieldTable::getList([
		'filter' => ['=ENTITY_ID' => 'HLBLOCK_' . $fixtureHiBlockId],
		'select' => ['ID'],
	]);
	$userField = new CUserTypeEntity();
	while ($field = $fields->fetch()) {
		$userField->Delete((int)$field['ID']);
	}

	HighloadBlockLangTable::delete([
		'ID' => $fixtureHiBlockId,
		'LID' => LANGUAGE_ID,
	]);
	HighloadBlockTable::delete($fixtureHiBlockId);
	$fixtureHiBlockId = 0;
});

it('creates and uses a highload block with string and enumeration fields', function () use (&$fixtureHiBlockId): void {
	$suffix = bin2hex(random_bytes(6));
	$name = 'TestHiBlock' . $suffix;
	$tableName = 'b_hlbd_test_' . $suffix;
	$localizedName = 'Integration HL block ' . $suffix;

	$addResult = HiBlock::addHiBlock($name, $tableName);
	expect($addResult->isSuccess())->toBeTrue(implode('; ', $addResult->getErrorMessages()));
	$fixtureHiBlockId = (int)$addResult->getId();

	$langResult = HighloadBlockLangTable::add([
		'ID' => $fixtureHiBlockId,
		'LID' => LANGUAGE_ID,
		'NAME' => $localizedName,
	]);
	expect($langResult->isSuccess())->toBeTrue(implode('; ', $langResult->getErrorMessages()));

	$titleFieldId = HiBlock::addHiBlockField([
		'HLBLOCK_ID' => $fixtureHiBlockId,
		'CODE' => 'TITLE',
		'SORT' => 100,
		'REQUIRED' => 'Y',
		'IS_SEARCHABLE' => 'Y',
		'NAME' => 'Title',
		'HELP' => 'Integration test title',
	]);
	expect($titleFieldId)->toBeInt()->toBeGreaterThan(0);

	$enumField = new CUserTypeEntity();
	$statusFieldId = $enumField->Add([
		'ENTITY_ID' => 'HLBLOCK_' . $fixtureHiBlockId,
		'FIELD_NAME' => 'UF_STATUS',
		'USER_TYPE_ID' => 'enumeration',
		'XML_ID' => '',
		'SORT' => 200,
		'MULTIPLE' => 'N',
		'MANDATORY' => 'N',
		'SHOW_FILTER' => 'Y',
		'SHOW_IN_LIST' => 'Y',
		'EDIT_IN_LIST' => 'Y',
		'IS_SEARCHABLE' => 'N',
		'EDIT_FORM_LABEL' => [LANGUAGE_ID => 'Status'],
	]);
	expect($statusFieldId)->toBeInt()->toBeGreaterThan(0);

	$enum = new CUserFieldEnum();
	$enumSaved = $enum->SetEnumValues((int)$statusFieldId, [
		'n0' => ['VALUE' => 'Active', 'DEF' => 'Y', 'SORT' => 100],
		'n1' => ['VALUE' => 'Archived', 'DEF' => 'N', 'SORT' => 200],
	]);
	expect($enumSaved)->toBeTrue();

	$byId = HiBlock::getHightloadBlockTable($fixtureHiBlockId, 'Ignored');
	$byName = HiBlock::getHightloadBlockTable(0, $name);
	$dataManagerById = HiBlock::getDataManagerByHiId($fixtureHiBlockId);
	$dataManagerByCode = HiBlock::getDataManagerByHiCode($name);

	expect((int)$byId['ID'])->toBe($fixtureHiBlockId)
		->and($byName['NAME'])->toBe($name)
		->and($dataManagerById)->toBe($dataManagerByCode);

	$enumValues = HiBlock::getEnumPropertyValues((int)$statusFieldId);
	expect($enumValues)->toHaveCount(2);
	$activeEnumId = (int)$enumValues[0]['ID'];

	$rowResult = $dataManagerById::add([
		'UF_TITLE' => 'Created through DataManager',
		'UF_STATUS' => $activeEnumId,
	]);
	expect($rowResult->isSuccess())->toBeTrue(implode('; ', $rowResult->getErrorMessages()));
	$rowId = (int)$rowResult->getId();
	$rowDeleted = false;

	try {
		$row = $dataManagerByCode::getByPrimary($rowId)->fetch();
		$list = HiBlock::getList(['=ID' => $fixtureHiBlockId], ['*'], true, false);

		expect($row['UF_TITLE'])->toBe('Created through DataManager')
			->and((int)$row['UF_STATUS'])->toBe($activeEnumId)
			->and($list)->toHaveCount(1)
			->and((int)$list[0]['ID'])->toBe($fixtureHiBlockId)
			->and($list[0]['LOC']['NAME'])->toBe($localizedName)
			->and($list[0]['PROPERTIES'])->toHaveCount(2);

		$statusProperty = array_values(array_filter(
			$list[0]['PROPERTIES'],
			static fn(array $property): bool => $property['FIELD_NAME'] === 'UF_STATUS',
		))[0];
		expect($statusProperty['VALUE_LIST'])->toHaveCount(2)
			->and(array_column($statusProperty['VALUE_LIST'], 'VALUE'))->toBe(['Active', 'Archived']);

		$deleteResult = $dataManagerById::delete($rowId);
		expect($deleteResult->isSuccess())->toBeTrue(implode('; ', $deleteResult->getErrorMessages()));
		$rowDeleted = true;

		HiBlock::deleteUserField($fixtureHiBlockId, 'UF_TITLE');
		expect(UserFieldTable::getList([
			'filter' => [
				'=ENTITY_ID' => 'HLBLOCK_' . $fixtureHiBlockId,
				'=FIELD_NAME' => 'UF_TITLE',
			],
		])->fetch())->toBeFalse();
	} finally {
		if (!$rowDeleted) {
			$dataManagerById::delete($rowId);
		}
	}
});

it('uses the technical name when localization and properties are not requested', function () use (&$fixtureHiBlockId): void {
	$suffix = bin2hex(random_bytes(6));
	$name = 'UnlocalizedHiBlock' . $suffix;

	$addResult = HiBlock::addHiBlock($name, 'b_hlbd_unlocalized_' . $suffix);
	expect($addResult->isSuccess())->toBeTrue(implode('; ', $addResult->getErrorMessages()));
	$fixtureHiBlockId = (int)$addResult->getId();

	$list = HiBlock::getList(
		filter: ['=ID' => $fixtureHiBlockId],
		select: ['ID', 'NAME', 'TABLE_NAME'],
		getProps: false,
		useCache: true,
	);

	expect($list)->toHaveCount(1)
		->and((int)$list[0]['ID'])->toBe($fixtureHiBlockId)
		->and($list[0]['NAME'])->toBe($name)
		->and($list[0]['LOC'])->toBe(['NAME' => $name])
		->and($list[0])->not->toHaveKey('PROPERTIES')
		->and(HiBlock::getDataManagerByHiId(0))->toBeFalse()
		->and(HiBlock::getDataManagerByHiCode('   '))->toBeFalse()
		->and(HiBlock::getHightloadBlockTable(0, ''))->toBeNull();
});

it('caches custom settings separately for each highload block', function (): void {
	$names = [];
	$ids = [];
	$rows = [];
	$handlers = [];
	$outer = 'hipot_tests/settings/' . bin2hex(random_bytes(8));
	$events = \Bitrix\Main\EventManager::getInstance();
	$page = new class extends \Bitrix\Main\Composite\Page {
		public int $deletions = 0;

		public function delete(): bool
		{
			$this->deletions++;
			return true;
		}
	};
	try {
		foreach (['first', 'second'] as $value) {
			$suffix = bin2hex(random_bytes(6));
			$name = 'TestSettings' . $suffix;
			$add = HiBlock::addHiBlock($name, 'b_hlbd_settings_' . $suffix);
			expect($add->isSuccess())->toBeTrue(implode('; ', $add->getErrorMessages()));

			$id = (int)$add->getId();
			$ids[] = $id;
			$names[] = $name;
			expect(HiBlock::addHiBlockField(['HLBLOCK_ID' => $id, 'CODE' => 'CODE']))->toBeInt()
				->and(HiBlock::addHiBlockField(['HLBLOCK_ID' => $id, 'CODE' => 'VALUE']))->toBeInt();

			$dataClass = HiBlock::getDataManager($id);
			expect($dataClass)->not->toBeNull();
			$added = $dataClass::add(['UF_CODE' => 'example', 'UF_VALUE' => $value]);
			expect($added->isSuccess())->toBeTrue(implode('; ', $added->getErrorMessages()));
			$rows[] = (int)$added->getId();
		}

		HiBlockApps::setSettingsCompositePages($names[0], static fn() => [$page]);
		foreach (['OnAfterAdd', 'OnAfterUpdate', 'OnAfterDelete'] as $event) {
			$type = $names[0] . $event;
			$handlers[$type] = $events->addEventHandler('', $type, [HiBlockApps::class, 'clearCustomSettingsCacheHandler']);
		}
		expect(HiBlockApps::getCustomSettingsList($names[0], 60))->toBe(['example' => 'first'])
			->and(HiBlockApps::getCustomSettingsList($names[1], 60))->toBe(['example' => 'second']);
		$readOuter = static fn() => PhpCacher::cacheWithOptions(
			$outer,
			60,
			static fn() => HiBlockApps::getCustomSettingsList($names[0], 60)['example'],
			new \Hipot\BitrixUtils\PhpCacherOptions(taggedCache: true, cacheServiceName: ''),
		);
		expect($readOuter())->toBe('first');

		CBitrixComponent::includeComponentClass('hipot:hiblock.list');
		$warmList = static function (int|string $block): Closure {
			$component = new HiblockList();
			$component->initComponent('hipot:hiblock.list', '.default');
			$component->arParams = $component->onPrepareComponentParams([
				'HLBLOCK_ID'      => is_int($block) ? $block : '',
				'HLBLOCK_CODE'    => is_string($block) ? $block : '',
				'ORDER'           => ['ID' => 'ASC'],
				'NTOPCOUNT'       => 1,
				'NAV_TEMPLATE'    => '',
				'NAV_SHOW_ALWAYS' => 'N',
				'CACHE_TYPE'      => 'Y',
				'CACHE_TIME'      => 60,
				'CACHE_TIME_ORM'  => 0,
				'SET_CACHE_KEYS'  => ['ITEMS'],
			]);
			ob_start();
			try {
				$component->executeComponent();
			} finally {
				ob_end_clean();
			}
			$key = $component->getCacheID();
			$path = $component->getCachePath();
			return static fn() => \Bitrix\Main\Data\Cache::createInstance()->initCache(60, $key, $path);
		};
		$byId = $warmList($ids[0]);
		$byName = $warmList($names[0]);
		$other = $warmList($ids[1]);
		expect($byId())->toBeTrue()->and($byName())->toBeTrue()->and($other())->toBeTrue();

		$first = HiBlock::getDataManager($ids[0]);
		$second = HiBlock::getDataManager($ids[1]);
		$failed = new \Bitrix\Main\ORM\Event($first::getEntity(), 'OnAfterUpdate');
		$failed->addResult(new \Bitrix\Main\EventResult(\Bitrix\Main\EventResult::ERROR));
		HiBlockApps::clearCustomSettingsCacheHandler($failed);
		expect($page->deletions)->toBe(0)->and($byId())->toBeTrue()->and($byName())->toBeTrue();
		// Второй реестр не подписан. Изменение в БД выявит случайную очистку его кеша.
		expect($second::update($rows[1], ['UF_VALUE' => 'not cached'])->isSuccess())->toBeTrue();
		expect($first::update($rows[0], ['UF_VALUE' => 'changed'])->isSuccess())->toBeTrue()
			->and(HiBlockApps::getCustomSettingsList($names[0], 60))->toBe(['example' => 'changed'])
			->and(HiBlockApps::getCustomSettingsList($names[1], 60))->toBe(['example' => 'second'])
			->and($byId())->toBeFalse()->and($byName())->toBeFalse()->and($other())->toBeTrue();
		if (defined('BX_COMP_MANAGED_CACHE')) {
			expect($readOuter())->toBe('changed');
		}
		$added = $first::add(['UF_CODE' => 'new', 'UF_VALUE' => 'added']);
		expect($added->isSuccess())->toBeTrue()
			->and(HiBlockApps::getCustomSettingsList($names[0], 60))->toBe(['example' => 'changed', 'new' => 'added']);
		expect($first::delete($added->getId())->isSuccess())->toBeTrue()
			->and(HiBlockApps::getCustomSettingsList($names[0], 60))->toBe(['example' => 'changed'])
			->and($page->deletions)->toBe(3);
	} finally {
		PhpCacher::clearDirByTag($outer);
		foreach ($handlers as $type => $handler) {
			$events->removeEventHandler('', $type, $handler);
		}
		foreach ($names as $name) {
			HiBlockApps::setSettingsCompositePages($name, null);
			PhpCacher::clearEntry(HiBlockApps::CS_CACHE_TAG, ['hiBlockName' => $name]);
			PhpCacher::clearByManagedTags(HiBlockApps::CS_CACHE_TAG . ':' . $name);
		}
		if (!defined('BX_COMP_MANAGED_CACHE')) {
			foreach (array_merge($names, $ids) as $identifier) {
				\Bitrix\Main\Data\Cache::createInstance()->cleanDir('/' . SITE_ID . HiBlockApps::listCacheDirectory($identifier));
			}
		}
		foreach ($ids as $id) {
			HighloadBlockTable::delete($id);
		}
	}
});
