<?php

declare(strict_types=1);

use Hipot\Components\HiblockList;
use Hipot\Components\IblockList;
use Hipot\Components\IblockSection;

it('shares only equivalent pagination cache entries', function (string $name, string $class, int $top, int $size, bool $paged): void {
	CBitrixComponent::includeComponentClass($name);
	$component = new $class();
	$component->initComponent($name, '.default');
	$request = $_REQUEST;
	$navNum = $GLOBALS['NavNum'] ?? null;
	$path = '/hipot_tests/pagination/' . bin2hex(random_bytes(8));
	$key = static function (array $query, string $allowAll = 'N', int $previous = 0) use ($component, $top, $size): string {
		$GLOBALS['NavNum'] = $previous;
		$_REQUEST = $query;
		$component->arParams = $component->onPrepareComponentParams([
			'CACHE_TYPE'               => 'Y',
			'CACHE_TIME'               => 60,
			'CACHE_TIME_ORM'           => 0,
			'NTOPCOUNT'                => $top,
			'PAGESIZE'                 => $size,
			'NAV_SHOW_ALL'             => $allowAll,
			'NAV_SHOW_ALWAYS'          => 'N',
			'NAV_TEMPLATE'             => '',
			'SELECT_CHAINS'            => 'N',
			'SELECT_CHAINS_DEPTH'      => 3,
			'SELECT_COUNT'             => 'N',
			'SELECT_COUNT_ELEM_FILTER' => [],
			'SELECTED_SECTION_CODE'    => '',
			'SELECTED_SECTION_ID'      => 0,
			'SECTION_CODE_PATH'        => 'N',
			'FILTER'                   => [],
			'SELECT'                   => [],
		]);
		$id = $component->getCacheID();
		expect($component->arParams['PAGEN_1'])->toBe((int)($query['PAGEN_1'] ?? 0))
			->and($component->arParams['SHOWALL_1'])->toBe((int)($query['SHOWALL_1'] ?? 0))
			->and($GLOBALS['NavNum'])->toBe($previous);
		return $id;
	};

	try {
		$first = $key([]);
		expect($key(['PAGEN_1' => 1]))->toBe($first)
			->and($key(['PAGEN_1' => -1, 'SHOWALL_1' => 1]))->toBe($first)
			->and($component->getCacheID(['group']))->not->toBe($first);
		$second = $key(['PAGEN_1' => 2]);
		expect($second !== $first)->toBe($paged);
		$all = $key(['SHOWALL_1' => 1], 'Y');
		expect($key(['PAGEN_1' => 3, 'SHOWALL_1' => 1], 'Y'))->toBe($all)
			->and($key([], 'Y') !== $all)->toBe($paged);
		if ($paged && $class !== HiblockList::class) {
			$next = $key(['PAGEN_2' => 2], 'N', 1);
			expect($key(['PAGEN_2' => 3], 'N', 1))->not->toBe($next)
				->and($key([], 'N', 1))->not->toBe($first);
		}

		$key([]);
		expect($component->startResultCache(false, false, $path))->toBeTrue();
		$component->arResult = ['marker' => 'first'];
		$component->endResultCache();
		$component->arResult = [];
		$key(['PAGEN_1' => 2, 'SHOWALL_1' => 1]);
		$miss = $component->startResultCache(false, false, $path);
		if ($miss) {
			$component->abortResultCache();
		}
		expect($miss)->toBe($paged);
		if (!$paged) {
			expect($component->arResult['marker'])->toBe('first');
		}
	} finally {
		$_REQUEST = $request;
		$GLOBALS['NavNum'] = $navNum;
		\Bitrix\Main\Data\Cache::createInstance()->cleanDir($path);
	}
})->with([
	'list without pager' => ['hipot:iblock.list', IblockList::class, 0, 0, false],
	'list top priority'  => ['hipot:iblock.list', IblockList::class, 5, 10, false],
	'list pages'         => ['hipot:iblock.list', IblockList::class, 0, 10, true],
	'sections'           => ['hipot:iblock.section', IblockSection::class, 0, 0, false],
	'section pages'      => ['hipot:iblock.section', IblockSection::class, 0, 10, true],
	'HL top priority'    => ['hipot:hiblock.list', HiblockList::class, 5, 10, false],
	'HL default size'    => ['hipot:hiblock.list', HiblockList::class, 0, 0, true],
	'HL pages'           => ['hipot:hiblock.list', HiblockList::class, 0, 10, true],
]);
