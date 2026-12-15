<?php
/**
 * hipot studio source file
 * User: <hipot AT ya DOT ru>
 * Date: 02.01.2019 21:47
 * @version pre 1.0
 */
/** @noinspection AutoloadingIssuesInspection */

namespace Hipot\Components;

use Bitrix\Iblock\PropertyIndex\Facet;
use Bitrix\Iblock\SectionTable;
use Bitrix\Main\Loader;
use Hipot\Services\BitrixEngine;
use Hipot\Utils\UUtils;

/**
 * Компонент выбора списка всех секций.
 * Может использоваться для постоения рубрикатора (вместо меню) для секций
 *
 * <code>
 * $arParams:
 * / IBLOCK_ID - Инфоблок из которого выбираем
 * / SELECTED_SECTION_ID - ID выбранной секции (если это страница секции)
 * / SELECTED_SECTION_CODE - CODE выбранной секции (если это страница секции)
 * / SECTION_CODE_PATH = Y если используется SECTION_CODE_PATH в настройках ИБ
 * / CACHE_TIME - понятно
 * / ORDER - сортировка выбираемых секций
 * / FILTER - дополнительный фильтр; SECTION_ID выбирает все вложенные разделы указанного родителя
 * / ID_FIRST_QUERY Y|N сначала выбрать ID, затем загрузить полные данные найденных разделов
 * / SELECT_COUNT Y|N добавить ELEMENT_CNT_FROM_ELEMS с учётом SELECT_COUNT_ELEM_FILTER
 * / SELECT_COUNT_ELEM_FILTER - дополнительный фильтр для определения кол-ва элементов в секции через
 * 		CIBlockElement::GetList (см. параметр SELECT_COUNT)
 * / INCLUDE_SEO Y|N Вывести ли СЕО по секции (если это страница секции с SELECTED_SECTION_ID или SELECTED_SECTION_CODE)
 * / ADDON_PRE_CHAINS - массив массивов дополнительных пунктов, которые нужно включить в хлебные крошки до выбранной
 * 		секции (требует INCLUDE_SEO => Y), структура одного массива array('TEXT' => 'Страница', 'URL' => '/page.php')
 * / SET_404 Y|N подключать ли вывод 404й ошибки
 * / INCLUDE_TEMPLATE_WITH_EMPTY_ITEMS Y|N подключить ли шаблон компонента, в случае если не выбрано ни одной секции
 *
 * / PAGESIZE / сколько элементов на странице, при постраничной навигации
 * / NAV_TEMPLATE / шаблон постранички (по-умолчанию .default)
 * / NAV_SHOW_ALWAYS / показывать ли постаничку всегда (по-умолчанию N)
 * / NAV_SHOW_ALL / (разрешить ли вывод ссылки по просмотру всех элементов на одной странице)
 * / NAV_PAGEWINDOW / ширина диапазона постранички, т.е. напр. тут ширина = 3 "1 .. 3 4 5 .. 50" (т.е. 3,4,5 - 3 шт)
 *
 *
 * $arResult
 * / SECTIONS - массив всех выбранных секций со всеми полями секций, а также двумя дополнительными:
 * 		SELECTED = Y - если секция выбрана из SELECTED_SECTION_ID или SELECTED_SECTION_CODE
 * 		ELEMENT_CNT_FROM_ELEMS - кол-во элементов с параметрами SELECT_COUNT_ELEM_FILTER
 * / CUR_SECTION - текущая секция со всеми полями, как и в массиве SECTIONS
 * </code>
 *
 * @see https://dev.1c-bitrix.ru/api_help/iblock/fields.php
 * @see https://dev.1c-bitrix.ru/api_help/iblock/classes/ciblocksection/getlist.php
 * @copyright 2026, hipot studio
 * @version 4.x, см. CHANGELOG.TXT
 */
final class IblockSection extends \CBitrixComponent
{
	use \Hipot\BitrixUtils\ComponentPaginationCache;

	private const COUNT_BATCH_SIZE = 500;

	public function onPrepareComponentParams($arParams)
	{
		\CPageOption::SetOptionString('main', 'nav_page_in_session', 'N');

		if (! isset($arParams['CACHE_TIME'])) {
			$arParams['CACHE_TIME'] = 3600;
		}

		$arParams['PAGEN_1'] = (int)($_REQUEST['PAGEN_1'] ?? 0);
		$arParams['SHOWALL_1'] = (int)($_REQUEST['SHOWALL_1'] ?? 0);
		$this->preparePaginationCache($arParams, (int)($arParams['PAGESIZE'] ?? 0) > 0);
		$arParams['NAV_TEMPLATE']			= (trim($arParams['NAV_TEMPLATE']) != '') ? $arParams['NAV_TEMPLATE'] : '';
		$arParams['NAV_SHOW_ALWAYS']		= (trim($arParams['NAV_SHOW_ALWAYS']) == 'Y') ? 'Y' : 'N';
		$arParams['ID_FIRST_QUERY']       = (trim($arParams['ID_FIRST_QUERY'] ?? '') === 'Y') ? 'Y' : 'N';

		/**
		 * проверяем выбранную секцию (для организации рубрикаторов)
		 */
		$arParams['SELECTED_SECTION_ID']	= (int)$arParams['SELECTED_SECTION_ID'];
		if ($arParams['SECTION_CODE_PATH'] == 'Y') {
			$path                              = array_filter(explode('/', trim($arParams['SELECTED_SECTION_CODE'])));
			$arParams['SELECTED_SECTION_CODE'] = array_pop($path);
			$path                              = array_filter(explode('/', trim($arParams['FILTER']['CODE'])));
			$arParams['FILTER']['CODE']        = array_pop($path);
		} else {
			$arParams['SELECTED_SECTION_CODE'] = trim($arParams['SELECTED_SECTION_CODE']);
		}
		$arParams['SELECT_COUNT']			   = $arParams['SELECT_COUNT'] === 'Y';

		$arParams['SELECT_COUNT_ELEM_FILTER']  = (array)$arParams['SELECT_COUNT_ELEM_FILTER'];
		$arParams['SELECT']                    = (array)$arParams['SELECT'];
		$arParams['FILTER']                    = (array)$arParams['FILTER'];

		$arParams['IS_SHOW_INCLUDE_AREAS'] = BitrixEngine::getCurrentUserD0()->IsAuthorized() ? BitrixEngine::getAppD0()->GetShowIncludeAreas() : false;

		return $arParams;
	}

	public function executeComponent()
	{
		if ($this->startResultCache(false)) {
			Loader::requireModule('iblock');
			$rsSections = \CIBlockSection::GetList(
				$this->arParams['ORDER'] ?: ['SORT' => 'ASC'],
				$this->getSectionFilter(),
				false,
				$this->usesIdFirstQuery() ? ['ID'] : $this->arParams['SELECT'],
				$this->getNavigationParams(),
			);
			$rsNavigation = $rsSections;
			$sections = $this->usesIdFirstQuery()
				? $this->hydrateSectionsByIds($this->fetchSectionIds($rsSections))
				: $rsSections;

			$rows = $this->iterateSections($sections);
			if ($this->arParams['SELECT_COUNT']) {
				$rows = $this->withElementCounts($rows);
			}
			foreach ($rows as $section) {
				$this->arResult['SECTIONS'][] = $this->prepareSection($section);
			}

			if (empty($this->arResult['SECTIONS'])) {
				$this->handleEmptyResult();
			} else {
				$this->prepareNavigation($rsNavigation);
				$this->setResultCacheKeys(['CUR_SECTION']);
				$this->includeComponentTemplate();
			}
		}

		if ($this->arParams['INCLUDE_SEO'] == 'Y' && !empty($this->arResult['CUR_SECTION'])) {
			$this->includeSectionSEO();
		}

		return $this->arResult;
	}

	private function usesIdFirstQuery(): bool
	{
		return $this->arParams['ID_FIRST_QUERY'] === 'Y';
	}

	/**
	 * @param \CIBlockResult $sections
	 * @return int[]
	 */
	private function fetchSectionIds($sections): array
	{
		$ids = [];
		while ($section = $sections->Fetch()) {
			$id = (int)$section['ID'];
			if ($id > 0) {
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	/**
	 * @param int[] $ids
	 * @return array<int, array>
	 */
	private function hydrateSectionsByIds(array $ids): array
	{
		if (empty($ids)) {
			return [];
		}

		$select = $this->arParams['SELECT'];
		if (!empty($select) && !in_array('ID', $select, true)) {
			$select[] = 'ID';
		}

		$result = \CIBlockSection::GetList(
			[],
			[
				'IBLOCK_ID' => $this->arParams['IBLOCK_ID'],
				'ID' => $ids,
			],
			false,
			$select,
			['nTopCount' => count($ids)],
		);
		$sectionsById = [];
		while ($section = $result->GetNext()) {
			$sectionsById[(int)$section['ID']] = $section;
		}

		$sections = [];
		foreach ($ids as $id) {
			if (isset($sectionsById[$id])) {
				$sections[] = $sectionsById[$id];
			}
		}

		return $sections;
	}

	/**
	 * @param \CIBlockResult|array $sections
	 * @return \Generator<int, array>
	 */
	private function iterateSections($sections): \Generator
	{
		if (is_array($sections)) {
			yield from $sections;
			return;
		}

		while ($section = $sections->GetNext()) {
			yield $section;
		}
	}

	private function getSectionFilter(): array
	{
		$filter = array_merge(
			['IBLOCK_ID' => $this->arParams['IBLOCK_ID'], 'ACTIVE' => 'Y'],
			$this->arParams['FILTER'],
		);
		$parentSectionId = (int)($filter['SECTION_ID'] ?? 0);
		if ($parentSectionId <= 0) {
			return $filter;
		}

		$parentSection = SectionTable::query()
			->setSelect(['ID', 'LEFT_MARGIN', 'RIGHT_MARGIN', 'DEPTH_LEVEL'])
			->where('ID', $parentSectionId)
			->where('IBLOCK_ID', (int)$this->arParams['IBLOCK_ID'])
			->setCacheTtl((int)$this->arParams['CACHE_TIME'])->cacheJoins(true)
			->fetch();
		unset($filter['SECTION_ID']);

		if (!$parentSection) {
			$filter['ID'] = false;
			return $filter;
		}

		return array_merge($filter, [
			'>LEFT_MARGIN' => $parentSection['LEFT_MARGIN'],
			'<RIGHT_MARGIN' => $parentSection['RIGHT_MARGIN'],
			'>DEPTH_LEVEL' => $parentSection['DEPTH_LEVEL'],
		]);
	}

	private function getNavigationParams(): array|false
	{
		if ((int)$this->arParams['PAGESIZE'] <= 0) {
			return false;
		}

		return [
			'nPageSize' => (int)$this->arParams['PAGESIZE'],
			'bShowAll' => $this->arParams['NAV_SHOW_ALL'] === 'Y',
		];
	}

	private function prepareSection(array $section): array
	{
		if ($this->isCurrentSection($section)) {
			$this->arResult['CUR_SECTION'] = $section;
			$section['SELECTED'] = 'Y';
		}

		return $section;
	}

	private function withElementCounts(iterable $sections): \Generator
	{
		$filter = array_merge(
			[
				'IBLOCK_ID'           => $this->arParams['IBLOCK_ID'],
				'ACTIVE'              => 'Y',
				'INCLUDE_SUBSECTIONS' => 'N',
			],
			$this->arParams['SELECT_COUNT_ELEM_FILTER'],
		);
		unset($filter['SECTION_ID']);
		$batch = [];
		foreach ($sections as $section) {
			$batch[] = $section;
			if (count($batch) === self::COUNT_BATCH_SIZE) {
				yield from $this->countBatch($batch, $filter);
				$batch = [];
			}
		}
		if ($batch) {
			yield from $this->countBatch($batch, $filter);
		}
	}

	private function countBatch(array $sections, array $filter): \Generator
	{
		$ids = array_unique(array_map(static fn(array $row): int => (int)($row['ID'] ?? 0), $sections));
		$counts = count($ids) > 1 && min($ids) > 0 && $this->canGroupCounts($filter)
			? $this->groupCounts($ids, $filter)
			: null;
		if ($counts === null) {
			$counts = [];
			foreach ($ids as $id) {
				$filter['SECTION_ID'] = $id;
				$counts[$id] = (int)\CIBlockElement::GetList(['SORT' => 'ASC'], $filter, [], false, ['ID']);
			}
		}
		foreach ($sections as $section) {
			$section['ELEMENT_CNT_FROM_ELEMS'] = $counts[(int)($section['ID'] ?? 0)] ?? 0;
			yield $section;
		}
	}

	private function canGroupCounts(array $filter): bool
	{
		// GetList проверяет права до prepareSql. Условия раздела должны применяться к той же привязке.
		if (
			($filter['CHECK_PERMISSIONS'] ?? 'N') === 'Y'
			|| strtoupper($filter['LOGIC'] ?? 'AND') !== 'AND'
			|| isset($filter['FACET_OPTIONS'])
			|| !is_numeric($filter['IBLOCK_ID'])
			|| (int)$filter['IBLOCK_ID'] <= 0
		) {
			return false;
		}
		foreach (array_keys($filter) as $key) {
			if (preg_match('/^[^a-z]*(SECTION_ID|SECTION_CODE|SECTION_ACTIVE|SECTION_GLOBAL_ACTIVE|SUBSECTION)$/i', (string)$key)) {
				return false;
			}
		}
		return true;
	}

	private function groupCounts(array $ids, array $filter): ?array
	{
		$bindings = $this->sectionBindingsSql($ids, $filter);
		if ($bindings === null) {
			return null;
		}
		// Сохраняем обработку свойств, цен, дат и COUNT(DISTINCT ...) из ядра.
		$elements = new \CIBlockElement();
		$elements->prepareSql(['ID'], $filter, [], ['SORT' => 'ASC']);

		$result = BitrixEngine::getInstance()->getConnection()->query("
			SELECT bindings.SECTION_ID, {$elements->sSelect}
			FROM {$elements->sFrom}
			INNER JOIN ({$bindings}) bindings ON bindings.IBLOCK_ELEMENT_ID = BE.ID
			WHERE 1=1 {$elements->sWhere}
			GROUP BY bindings.SECTION_ID
		");

		$counts = [];
		while ($row = $result->fetch()) {
			$counts[(int)$row['SECTION_ID']] = (int)$row['CNT'];
		}
		return $counts;
	}

	private function sectionBindingsSql(array $ids, array $filter): ?string
	{
		$idList = implode(',', array_map('intval', $ids));
		$includeChildren = $filter['INCLUDE_SUBSECTIONS'] === 'Y';
		// PropertyIndex\QueryBuilder заменяет одиночный SECTION_ID на фасет привязки.
		$facet = new Facet((int)$filter['IBLOCK_ID']);
		if ($filter['ACTIVE'] === 'Y' && $facet->isValid()) {
			// Ядро может заменить фасет привязки фасетами свойств или предложений.
			foreach ($filter as $key => $value) {
				if (
					preg_match('/^(=|>=|<=|><)PROPERTY(_\d+)?$/i', (string)$key)
					|| ($key === '=ID' && is_object($value))
					|| $key === 'SUBQUERY'
				) {
					return null;
				}
			}
			$table = $facet->getStorage()->getTableName();
			$direct = $includeChildren ? '' : 'AND INCLUDE_SUBSECTIONS = 1';
			return "SELECT SECTION_ID, ELEMENT_ID AS IBLOCK_ELEMENT_ID
				FROM {$table}
				WHERE SECTION_ID IN ({$idList}) AND FACET_ID = 1 AND VALUE_NUM = 0 AND VALUE = 0 {$direct}";
		}

		$scope = $filter['SECTION_SCOPE'] ?? '';
		$scopeSql = match (true) {
			$scope === 'IBLOCK'                               => 'AND link.ADDITIONAL_PROPERTY_ID IS NULL',
			$scope === 'PROPERTY'                             => 'AND link.ADDITIONAL_PROPERTY_ID IS NOT NULL',
			preg_match('/^PROPERTY_(\d+)$/', $scope, $m) === 1 => 'AND link.ADDITIONAL_PROPERTY_ID = ' . (int)$m[1],
			default                                           => '',
		};

		// Один элемент может быть привязан к нескольким потомкам одного раздела.
		$join = $includeChildren
			? 'INNER JOIN b_iblock_section child ON child.ID = link.IBLOCK_SECTION_ID
			   INNER JOIN b_iblock_section parent ON parent.IBLOCK_ID = child.IBLOCK_ID
			       AND parent.LEFT_MARGIN <= child.LEFT_MARGIN AND parent.RIGHT_MARGIN >= child.RIGHT_MARGIN'
			: 'INNER JOIN b_iblock_section parent ON parent.ID = link.IBLOCK_SECTION_ID';
		return "SELECT DISTINCT parent.ID AS SECTION_ID, link.IBLOCK_ELEMENT_ID
			FROM b_iblock_section_element link
			{$join}
			WHERE parent.ID IN ({$idList}) {$scopeSql}";
	}

	private function isCurrentSection(array $section): bool
	{
		return (int)$section['ID'] === (int)$this->arParams['SELECTED_SECTION_ID']
			|| ($this->arParams['SELECTED_SECTION_CODE'] !== ''
				&& $section['CODE'] !== ''
				&& $section['CODE'] === $this->arParams['SELECTED_SECTION_CODE']);
	}

	private function handleEmptyResult(): void
	{
		$this->abortResultCache();
		if ($this->arParams['SET_404'] === 'Y') {
			UUtils::setStatusNotFound(true);
		}
		if ($this->arParams['INCLUDE_TEMPLATE_WITH_EMPTY_ITEMS'] === 'Y') {
			$this->includeComponentTemplate();
		}
	}

	/** @param \CIBlockResult $sections */
	private function prepareNavigation($sections): void
	{
		if ((int)$this->arParams['PAGESIZE'] <= 0) {
			return;
		}
		if ((int)$this->arParams['NAV_PAGEWINDOW'] > 0) {
			$sections->nPageWindow = (int)$this->arParams['NAV_PAGEWINDOW'];
		}

		$this->arResult['NAV_STRING'] = $sections->GetPageNavStringEx(
			$navComponentObject,
			'',
			$this->arParams['NAV_TEMPLATE'],
			$this->arParams['NAV_SHOW_ALWAYS'] === 'Y',
			$this,
		);
	}

	public function includeSectionSEO()
	{
		$arParams =& $this->arParams;
		$arResult =& $this->arResult;

		BitrixEngine::getAppD0()->SetTitle($arResult['CUR_SECTION']['NAME']);
		/**
		 * иногда требуется добавить несколько ссылок в хлебные крошки до включения самого выбранного раздела
		 */
		foreach ($arParams['ADDON_PRE_CHAINS'] as $arPre) {
			BitrixEngine::getAppD0()->AddChainItem($arPre['TEXT'], $arPre['URL']);
		}
		BitrixEngine::getAppD0()->AddChainItem($arResult['CUR_SECTION']['NAME'], $arResult['CUR_SECTION']['SECTION_PAGE_URL']);
	}
}
