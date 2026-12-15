<?php

declare(strict_types=1);

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Loader;
use Bitrix\Main\UserFieldTable;
use Hipot\BitrixUtils\HiBlock;
use Hipot\Components\HiblockList;
use function Opis\Closure\serialize as serializeClosure;

$fixtureHiBlockId = 0;
$fixtureHiBlockName = '';
$fixtureDataClass = null;
$fixtureRowIds = [];

beforeAll(function (): void {
	Loader::requireModule('highloadblock');
	Loader::requireModule('iblock');
});

beforeEach(function () use (
	&$fixtureHiBlockId,
	&$fixtureHiBlockName,
	&$fixtureDataClass,
	&$fixtureRowIds,
): void {
	$suffix = bin2hex(random_bytes(6));
	$fixtureHiBlockName = 'ComponentTestHiBlock' . $suffix;
	$fixtureRowIds = [];

	$addResult = HiBlock::addHiBlock(
		$fixtureHiBlockName,
		'b_hlbd_component_test_' . $suffix,
	);
	expect($addResult->isSuccess())->toBeTrue(implode('; ', $addResult->getErrorMessages()));
	$fixtureHiBlockId = (int)$addResult->getId();

	foreach (['TITLE' => 100, 'STATUS' => 200] as $code => $sort) {
		$fieldId = HiBlock::addHiBlockField([
			'HLBLOCK_ID' => $fixtureHiBlockId,
			'CODE' => $code,
			'SORT' => $sort,
			'REQUIRED' => 'N',
			'IS_SEARCHABLE' => 'Y',
			'NAME' => ucfirst(strtolower($code)),
			'HELP' => "Component test {$code}",
		]);
		expect($fieldId)->toBeInt()->toBeGreaterThan(0);
	}

	$hlblock = HighloadBlockTable::getByPrimary($fixtureHiBlockId)->fetch();
	expect($hlblock)->toBeArray();
	$fixtureDataClass = HighloadBlockTable::compileEntity($hlblock)->getDataClass();

	foreach ([
		['UF_TITLE' => "A visible {$suffix}", 'UF_STATUS' => 'visible'],
		['UF_TITLE' => "B visible {$suffix}", 'UF_STATUS' => 'visible'],
		['UF_TITLE' => "C hidden {$suffix}", 'UF_STATUS' => 'hidden'],
	] as $row) {
		$rowResult = $fixtureDataClass::add($row);
		expect($rowResult->isSuccess())->toBeTrue(implode('; ', $rowResult->getErrorMessages()));
		$fixtureRowIds[] = (int)$rowResult->getId();
	}
});

afterEach(function () use (
	&$fixtureHiBlockId,
	&$fixtureHiBlockName,
	&$fixtureDataClass,
	&$fixtureRowIds,
): void {
	if ($fixtureDataClass !== null) {
		foreach (array_reverse($fixtureRowIds) as $rowId) {
			$fixtureDataClass::delete($rowId);
		}
	}

	if ($fixtureHiBlockId > 0) {
		$fields = UserFieldTable::getList([
			'filter' => ['=ENTITY_ID' => 'HLBLOCK_' . $fixtureHiBlockId],
			'select' => ['ID'],
		]);
		$userField = new CUserTypeEntity();
		while ($field = $fields->fetch()) {
			$userField->Delete((int)$field['ID']);
		}

		HighloadBlockTable::delete($fixtureHiBlockId);
	}

	$fixtureHiBlockId = 0;
	$fixtureHiBlockName = '';
	$fixtureDataClass = null;
	$fixtureRowIds = [];
});

it('selects filters sorts and modifies highload-block rows by id', function () use (&$fixtureHiBlockId): void {
	/** @var CMain $APPLICATION */
	global $APPLICATION;

	$modifyItem = static function (array &$item): void {
		$item['PRE'] = ($item['~UF_TITLE'] ?? 'missing-title') . '|modified';
	};

	ob_start();
	try {
		$result = $APPLICATION->IncludeComponent(
			'hipot:hiblock.list',
			'.default',
			[
				'HLBLOCK_ID' => $fixtureHiBlockId,
				'HLBLOCK_CODE' => '',
				'ORDER' => ['UF_TITLE' => 'DESC'],
				'SELECT' => ['UF_TITLE', 'UF_STATUS'],
				'FILTER' => ['=UF_STATUS' => 'visible'],
				'GROUP_BY' => [],
				'ID_FIRST_QUERY' => 'Y',
				'NTOPCOUNT' => 2,
				'PAGESIZE' => 0,
				'NAV_TEMPLATE' => '',
				'NAV_SHOW_ALWAYS' => 'N',
				'NAV_SHOW_ALL' => 'N',
				'NAV_TITLE' => '',
				'SET_404' => 'N',
				'ALWAYS_INCLUDE_TEMPLATE' => 'Y',
				'SET_CACHE_KEYS' => ['ITEMS'],
				'~MODIFY_ITEM' => serializeClosure($modifyItem),
				'CACHE_TYPE' => 'N',
				'CACHE_TIME' => 0,
				'CACHE_TIME_ORM' => 0,
			],
			false,
			['HIDE_ICONS' => 'Y'],
			true,
		);
	} finally {
		$rendered = (string)ob_get_clean();
	}

	expect(class_exists(HiblockList::class, false))
		->toBeTrue()
		->and($result)->toBeArray()
		->and($result['ITEMS'])->toHaveCount(2)
		->and($result['ITEMS'][0]['~UF_TITLE'])->toStartWith('B visible ')
		->and($result['ITEMS'][1]['~UF_TITLE'])->toStartWith('A visible ')
		->and($result['ITEMS'][0]['~UF_STATUS'])->toBe('visible')
		->and($result['ITEMS'][0]['fields'])->toHaveKeys(['UF_TITLE', 'UF_STATUS'])
		->and($rendered)->toContain(
			$result['ITEMS'][0]['~UF_TITLE'] . '|modified',
			$result['ITEMS'][1]['~UF_TITLE'] . '|modified',
		)
		->and($rendered)->not->toContain('C hidden ', 'missing-title');
});

it('paginates highload rows in SQL and preserves Bitrix navigation', function (
	string $idFirst,
	int $page,
	int $size,
	bool $allowAll,
	bool $showAll,
	array $expectedIndexes,
	int $expectedPage,
	int $expectedSize,
	array $filter = [],
	int $total = 3,
	array $group = [],
) use (
	&$fixtureHiBlockId,
	&$fixtureRowIds,
	&$fixtureDataClass,
): void {
	/** @var CMain $APPLICATION */
	global $APPLICATION;

	$request = $_REQUEST;
	$navNum = $GLOBALS['NavNum'] ?? null;
	$GLOBALS['NavNum'] = 0;
	$_REQUEST['PAGEN_1'] = $page;
	$_REQUEST['SHOWALL_1'] = (int)$showAll;
	$connection = \Bitrix\Main\Application::getConnection();
	$tracker = $connection->startTracker(true);
	ob_start();
	try {
		$result = $APPLICATION->IncludeComponent(
			'hipot:hiblock.list',
			'.default',
			[
				'HLBLOCK_ID'              => $fixtureHiBlockId,
				'ORDER'                   => ['ID' => 'ASC'],
				'SELECT'                  => ['UF_TITLE'],
				'FILTER'                  => $filter,
				'GROUP_BY'                => $group,
				'ID_FIRST_QUERY'          => $idFirst,
				'NTOPCOUNT'               => 0,
				'PAGESIZE'                => $size,
				'NAV_TEMPLATE'            => '',
				'NAV_SHOW_ALWAYS'         => 'N',
				'NAV_SHOW_ALL'            => $allowAll ? 'Y' : 'N',
				'NAV_TITLE'               => '',
				'SET_404'                 => 'N',
				'ALWAYS_INCLUDE_TEMPLATE' => 'Y',
				'SET_CACHE_KEYS'          => ['ITEMS', 'NAV_RESULT', 'NAV_STRING', 'NAV_CACHED_DATA'],
				'CACHE_TYPE'              => 'N',
				'CACHE_TIME'              => 0,
				'CACHE_TIME_ORM'          => 0,
			],
			false,
			['HIDE_ICONS' => 'Y'],
			true,
		);
	} finally {
		ob_end_clean();
		$connection->stopTracker();
		$_REQUEST = $request;
		$GLOBALS['NavNum'] = $navNum;
	}

	$queries = [];
	foreach ($tracker->getQueries() as $query) {
		$sql = $query->getSql();
		if (str_contains($sql, $fixtureDataClass::getTableName()) && preg_match('/ORDER BY/i', $sql)) {
			$queries[] = $sql;
		}
	}
	expect($queries)->not->toBeEmpty();
	if ($allowAll && $showAll) {
		expect($queries[0])->not->toMatch('/\bLIMIT\b/i');
	} else {
		$offset = ($page - 1) * $expectedSize;
		$pattern = $offset > 0
			? "/\\bLIMIT\\s+(?:$offset\\s*,\\s*$expectedSize|$expectedSize\\s+OFFSET\\s+$offset)\\b/i"
			: "/\\bLIMIT\\s+(?:0\\s*,\\s*)?$expectedSize\\b/i";
		expect($queries[0])->toMatch($pattern);
	}

	expect($result)->toHaveKeys(['NAV_STRING', 'NAV_CACHED_DATA'])
		->and(array_map(static fn(array $row): int => (int)$row['ID'], $result['ITEMS']))
		->toBe(array_map(static fn(int $index): int => $fixtureRowIds[$index], $expectedIndexes))
		->and($result['NAV_RESULT'])->toBeInstanceOf(CDBResult::class)
		->and((int)$result['NAV_RESULT']->NavRecordCount)->toBe($total)
		->and((int)$result['NAV_RESULT']->NavPageSize)->toBe($expectedSize)
		->and((int)$result['NAV_RESULT']->NavPageNomer)->toBe($expectedPage)
		->and((int)$result['NAV_RESULT']->NavPageCount)->toBe((int)ceil($total / $expectedSize));
})->with([
	'first page'       => ['Y', 1, 2, false, false, [0, 1], 1, 2],
	'last page'        => ['N', 2, 2, false, false, [2], 2, 2],
	'id-first offset'  => ['Y', 2, 2, false, true, [2], 2, 2],
	'out of range'     => ['N', 4, 2, false, false, [0, 1], 1, 2],
	'show all'         => ['Y', 2, 2, true, true, [0, 1, 2], 1, 3],
	'default size'     => ['N', 1, 0, false, false, [0, 1, 2], 1, 10],
	'filtered groups'  => ['N', 2, 1, false, false, [1], 2, 1, ['=UF_STATUS' => 'visible'], 2, ['ID', 'UF_TITLE']],
	'empty filter'     => ['Y', 1, 2, false, false, [], 1, 2, ['=UF_STATUS' => 'missing'], 0],
]);

it('returns the same selected rows in single-query and id-first modes', function () use (
	&$fixtureHiBlockId,
): void {
	/** @var CMain $APPLICATION */
	global $APPLICATION;

	$runComponent = static function (string $idFirstQuery) use ($APPLICATION, &$fixtureHiBlockId): array {
		ob_start();
		try {
			$result = $APPLICATION->IncludeComponent(
				'hipot:hiblock.list',
				'.default',
				[
					'HLBLOCK_ID' => $fixtureHiBlockId,
					'ORDER' => ['UF_TITLE' => 'DESC'],
					'SELECT' => ['UF_TITLE', 'UF_STATUS'],
					'FILTER' => ['=UF_STATUS' => 'visible'],
					'GROUP_BY' => [],
					'ID_FIRST_QUERY' => $idFirstQuery,
					'NTOPCOUNT' => 2,
					'PAGESIZE' => 0,
					'NAV_TEMPLATE' => '',
					'NAV_SHOW_ALWAYS' => 'N',
					'NAV_SHOW_ALL' => 'N',
					'NAV_TITLE' => '',
					'SET_404' => 'N',
					'ALWAYS_INCLUDE_TEMPLATE' => 'Y',
					'SET_CACHE_KEYS' => ['ITEMS'],
					'CACHE_TYPE' => 'N',
					'CACHE_TIME' => 0,
					'CACHE_TIME_ORM' => 0,
				],
				false,
				['HIDE_ICONS' => 'Y'],
				true,
			);
		} finally {
			ob_end_clean();
		}

		return array_map(
			static fn(array $row): array => [
				'ID' => (int)$row['ID'],
				'UF_TITLE' => $row['~UF_TITLE'],
				'UF_STATUS' => $row['~UF_STATUS'],
			],
			$result['ITEMS'],
		);
	};

	expect($runComponent('Y'))->toBe($runComponent('N'));
});

it('resolves a highload block by symbolic code', function () use (&$fixtureHiBlockName, &$fixtureRowIds): void {
	/** @var CMain $APPLICATION */
	global $APPLICATION;

	$modifyItem = static function (array &$item): void {
		$item['PRE'] = 'resolved:' . ($item['~UF_TITLE'] ?? 'missing-title');
	};

	ob_start();
	try {
		$result = $APPLICATION->IncludeComponent(
			'hipot:hiblock.list',
			'.default',
			[
				'HLBLOCK_ID' => '',
				'HLBLOCK_CODE' => $fixtureHiBlockName,
				'ORDER' => ['ID' => 'ASC'],
				'SELECT' => ['UF_TITLE'],
				'FILTER' => ['=ID' => $fixtureRowIds[0]],
				'GROUP_BY' => [],
				'NTOPCOUNT' => 1,
				'PAGESIZE' => 0,
				'NAV_TEMPLATE' => '',
				'NAV_SHOW_ALWAYS' => 'N',
				'NAV_SHOW_ALL' => 'N',
				'NAV_TITLE' => '',
				'SET_404' => 'N',
				'ALWAYS_INCLUDE_TEMPLATE' => 'Y',
				'SET_CACHE_KEYS' => ['ITEMS'],
				'~MODIFY_ITEM' => serializeClosure($modifyItem),
				'CACHE_TYPE' => 'N',
				'CACHE_TIME' => 0,
				'CACHE_TIME_ORM' => 0,
			],
			false,
			['HIDE_ICONS' => 'Y'],
			true,
		);
	} finally {
		$rendered = (string)ob_get_clean();
	}

	expect($result)->toBeArray()
		->and($result['ITEMS'])->toHaveCount(1)
		->and((int)$result['ITEMS'][0]['ID'])->toBe($fixtureRowIds[0])
		->and($result['ITEMS'][0]['~UF_TITLE'])->toStartWith('A visible ')
		->and($rendered)->toContain('resolved:A visible ')
		->and($rendered)->not->toContain('missing-title');
});
