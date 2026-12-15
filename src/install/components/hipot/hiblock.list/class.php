<?php
/**
 * hipot studio source file
 * User: <info AT hipot-studio.com>
 */
/** @noinspection AutoloadingIssuesInspection */
namespace Hipot\Components;

defined('B_PROLOG_INCLUDED') || die();

use Bitrix\Highloadblock\HighloadBlockTable,
	Bitrix\Main\Loader,
	Hipot\Utils\UUtils;
use Hipot\BitrixUtils\HiBlockApps;
use Hipot\Services\BitrixEngine;

use function Opis\Closure\unserialize as UnserializeClosure; // from 4.4 version of a library
use function ShowError;

/**
 * Уникальный компонент списка из Hl-блока.
 * Концептуально параметры похожи на параметры iblock.list, см. справку и по нему.
 *
 * <code>
 * HLBLOCK_ID int  OR:
 * HLBLOCK_CODE string
 *
 * ORDER DEF: ["ID" => "DESC"]
 * SELECT DEF: [ID, *]
 * FILTER
 * ID_FIRST_QUERY Y/N DEF:N
 * PAGESIZE DEF:10 or
 * NTOPCOUNT (set both PAGESIZE and NTOPCOUNT has not sense)
 * GROUP_BY
 * NAV_SHOW_ALWAYS = Y/N DEF: N
 * NAV_TITLE
 * NAV_TEMPLATE
 * SET_404 = Y/N DEF: N
 * ALWAYS_INCLUDE_TEMPLATE = Y/N DEF: N
 * SET_CACHE_KEYS = []
 * CACHE_TIME (default component cache)
 * CACHE_TIME_ORM = 0 (use orm-getList cache)
 *
 * Пример вызова:
 * // new class extends Hipot\Components\HiblockList {};
 * $result = $APPLICATION->IncludeComponent('hipot:hiblock.list', '', [
 * 'HLBLOCK_ID'   => 0, // or
 * 'HLBLOCK_CODE' => '',
 * 'ORDER'        => ["ID" => "DESC"],
 * 'SELECT'       => ['ID', 'UF_*'],
 * 'FILTER'       => [],
 * 'GROUP_BY'     => [],
 * 'ID_FIRST_QUERY' => 'N',
 *
 * 'PAGESIZE'                => 10, // or
 * 'NTOPCOUNT'               => 10, // (set both PAGESIZE and NTOPCOUNT has not sensed)
 * 'NAV_SHOW_ALWAYS'         => 'N',
 * 'NAV_TITLE'               => '',
 * 'NAV_TEMPLATE'            => '.default',
 * 'SET_404'                 => 'N',
 * 'ALWAYS_INCLUDE_TEMPLATE' => 'Y',
 *
 * 'SET_CACHE_KEYS'     => [],
 * 'CACHE_TIME'         => 3600, // or
 * 'CACHE_TIME_ORM'     => 3600, // (use orm-getList cache)
 *
 *  // CUSTOM:
 * 'VERSION'            => '2.0',
 * 'IS_BETA_TESTER'     => IS_BETA_TESTER,
 * 'IS_CONTENT_MANAGER' => IS_CONTENT_MANAGER,
 * 'IS_AJAX'            => defined('IS_AJAX') && IS_AJAX ? 'Y' : 'N',
 * ]);
 * </code>
 */
class HiblockList extends \CBitrixComponent
{
	use \Hipot\BitrixUtils\ComponentPaginationCache;

	public const CACHE_TTL = 3600 * 24;

	/**
	 * @var string|null
	 */
	private ?string $entity_class = null;

	/**
	 * @param $arParams
	 * @return array|void
	 */
	public function onPrepareComponentParams($arParams)
	{
		\CPageOption::SetOptionString("main", "nav_page_in_session", "N");

		$arParams['PAGEN_1']			    = (int)($_REQUEST['PAGEN_1'] ?? 0);
		$arParams['SHOWALL_1']			    = (int)($_REQUEST['SHOWALL_1'] ?? 0);
		$this->preparePaginationCache(
			$arParams,
			(int)($arParams['NTOPCOUNT'] ?? 0) <= 0,
			max(1, $arParams['PAGEN_1']),
		);
		$arParams['NAV_TEMPLATE']		    = (trim($arParams['NAV_TEMPLATE']) != '') ? $arParams['NAV_TEMPLATE'] : '';
		$arParams['NAV_SHOW_ALWAYS']	    = (trim($arParams['NAV_SHOW_ALWAYS']) == 'Y') ? 'Y' : 'N';
		$arParams['ID_FIRST_QUERY']       = (trim($arParams['ID_FIRST_QUERY'] ?? '') === 'Y') ? 'Y' : 'N';
		$arParams['CACHE_TIME_ORM']         = (int)$arParams['CACHE_TIME_ORM'];

		return $arParams;
	}

	public function executeComponent()
	{
		global $USER_FIELD_MANAGER;

		// simplifier )
		$arParams     = &$this->arParams;
		$arResult     = &$this->arResult;

		if (! $this->includeRequiredModules()) {
			return false;
		}

		$identifier = is_numeric($arParams['HLBLOCK_ID'] ?? null)
			? (int)$arParams['HLBLOCK_ID']
			: (string)($arParams['HLBLOCK_CODE'] ?? '');
		$directory = HiBlockApps::listCacheDirectory($identifier);
		$cachePath = defined('BX_COMP_MANAGED_CACHE')
			? BitrixEngine::getInstance()->getManagedCache()->getCompCachePath($directory)
			: '/' . SITE_ID . $directory;
		if ($this->startResultCache(false, false, $cachePath)) {
			$hlblock = $this->getHlblock();
			if (empty($hlblock)) {
				ShowError('cant init HL-block');
				$this->abortResultCache();
				return false;
			}

			HiBlockApps::registerSettingsDependency($hlblock['NAME']);
			$entityClass = $this->resolveEntityClass($hlblock);
			if (empty($entityClass)) {
				return false;
			}

			// region parameters
			// sort
			if ($arParams["ORDER"]) {
				$arOrder = $arParams["ORDER"];
			} else {
				$arOrder = ["ID" => "DESC"];
			}

			$topCount = (int)($arParams['NTOPCOUNT'] ?? 0);

			$arSelect = ["*"];
			if (!empty($arParams["SELECT"])) {
				$arSelect = $arParams["SELECT"];
				$arSelect[] = "ID";
			}

			$arFilter = [];
			if (!empty($arParams["FILTER"])) {
				$arFilter = $arParams["FILTER"];
			}

			$arGroupBy = [];
			if (!empty($arParams["GROUP_BY"])) {
				$arGroupBy = $arParams["GROUP_BY"];
			}
			// endregion

			$queryCache = ["ttl" => $arParams['CACHE_TIME_ORM'], "cache_joins" => true];
			$query = [
				"order"  => $arOrder,
				"select" => $this->usesIdFirstQuery() ? ['ID'] : $arSelect,
				"filter" => $arFilter,
				"group"  => $arGroupBy,
				"cache"  => $queryCache
			];

			// region pager
			if ($topCount > 0) {
				$result = $entityClass::getList($query + ['limit' => $topCount]);
			} else {
				$result = $this->loadPage($entityClass, $query);

				$arResult["NAV_STRING"] = $result->GetPageNavStringEx(
					$navComponentObject,
					$arParams["NAV_TITLE"],
					$arParams["NAV_TEMPLATE"]
				);
				$arResult["NAV_CACHED_DATA"] = $navComponentObject->GetTemplateCachedData();
				$arResult["NAV_RESULT"] = $result;
			}
			// endregion

			// build results
			$arResult["ITEMS"] = [];
			$rows = $this->usesIdFirstQuery()
				? $this->hydrateRowsByIds($entityClass, $this->fetchRowIds($result), $arSelect, $queryCache)
				: $result;

			// uf info
			$fields = $USER_FIELD_MANAGER->GetUserFields('HLBLOCK_' . $hlblock['ID'], 0, LANGUAGE_ID);

			foreach ($this->iterateRows($rows) as $row) {
				$row = $this->prepareRow($row, $fields);

				$row['fields'] = $USER_FIELD_MANAGER->getUserFieldsWithReadyData(
					'HLBLOCK_'.$hlblock['ID'],
					$row,
					LANGUAGE_ID
				);

				$this->modifyItem($row);

				$arResult["ITEMS"][] = $row;
			}

			$bHasItems = count($arResult["ITEMS"]) > 0;
			if ($bHasItems) {
				// добавили сохранение ключей по параметру
				$arSetCacheKeys = [];
				if (is_array($arParams['SET_CACHE_KEYS'])) {
					$arSetCacheKeys = $arParams['SET_CACHE_KEYS'];
				}
				$this->setResultCacheKeys($arSetCacheKeys);
			} else {
				if ($arParams["SET_404"] == "Y") {
					UUtils::setStatusNotFound(true);
				}
				$this->abortResultCache();
			}

			if ($arParams["ALWAYS_INCLUDE_TEMPLATE"] == "Y" || $bHasItems) {
				$this->includeComponentTemplate();
			}
		}

		// IF NEED SOME USE WITH "SET_CACHE_KEYS"-params
		return $arResult;
	}

	private function loadPage(string $entityClass, array $query): \CDBResult
	{
		$navigation = new \CDBResult();
		$navigation->InitNavStartVars([
			'iNumPage'  => max(1, $this->arParams['PAGEN_1']),
			'nPageSize' => (int)($this->arParams['PAGESIZE'] ?? 0),
			'bShowAll'  => ($this->arParams['NAV_SHOW_ALL'] ?? 'N') === 'Y',
		]);

		$page = $navigation->NavShowAll ? 1 : $navigation->PAGEN;
		$size = $navigation->NavPageSize;
		if ($page - 1 > intdiv(PHP_INT_MAX, $size)) {
			$page = 1;
		}

		$query['count_total'] = true;
		if (!$navigation->NavShowAll) {
			$query['limit'] = $size;
			$query['offset'] = ($page - 1) * $size;
		}

		$result = $entityClass::getList($query);
		// Для пустой страницы ORM может вернуть offset вместо точного количества строк.
		// Как и NavStart, возвращаем первую страницу при выходе за границы.
		if ($page > 1 && !$result->getSelectedRowsCount()) {
			$page = 1;
			$query['offset'] = 0;
			$result = $entityClass::getList($query);
		}

		$total = (int)$result->getCount();
		$navigation->InitFromArray($result->fetchAll());
		$navigation->NavRecordCount = $total;
		$navigation->NavPageNomer = $page;
		$navigation->NavPageSize = $navigation->NavShowAll && $total > 0 ? $total : $size;
		$navigation->NavPageCount = (int)ceil($total / $navigation->NavPageSize);

		return $navigation;
	}

	private function includeRequiredModules(): bool
	{
		$requiredModules = ['highloadblock', 'iblock'];
		foreach ($requiredModules as $requiredModule) {
			if (! Loader::includeModule($requiredModule)) {
				ShowError($requiredModule . " not inslaled and required!");
				return false;
			}
		}

		return true;
	}

	private function getHlblock(): ?array
	{
		$hlblockId = $this->arParams['HLBLOCK_ID'];
		$hlblockCode = $this->arParams['HLBLOCK_CODE'];

		if (is_numeric($hlblockId)) {
			$hlblock = HighloadBlockTable::getByPrimary(
				$hlblockId,
				['cache' => ["ttl" => self::CACHE_TTL, "cache_joins" => true]]
			)->fetch();
		} else if (trim($hlblockCode) != '') {
			$hlblock = HighloadBlockTable::getList([
				'filter' => ['NAME' => $hlblockCode],
				'cache'  => ["ttl" => self::CACHE_TTL, "cache_joins" => true]
			])->fetch();
		} else {
			$hlblock = null;
		}

		return is_array($hlblock) ? $hlblock : null;
	}

	/**
	 * @return class-string<\Bitrix\Main\ORM\Data\DataManager>|null
	 * @throws \Bitrix\Main\SystemException
	 */
	private function resolveEntityClass(array $hlblock): ?string
	{
		$obEntity = HighloadBlockTable::compileEntity($hlblock);
		$this->entity_class = $obEntity->getDataClass();

		if (! class_exists($this->entity_class)) {
			if ($this->arParams["SET_404"] == "Y") {
				UUtils::setStatusNotFound(true);
			}
			ShowError('404 HighloadBlock not found');
			return null;
		}

		return $this->entity_class;
	}

	private function usesIdFirstQuery(): bool
	{
		return $this->arParams['ID_FIRST_QUERY'] === 'Y';
	}

	/**
	 * @param \CDBResult|\Bitrix\Main\DB\Result $result
	 * @return int[]
	 */
	private function fetchRowIds($result): array
	{
		$ids = [];
		while ($row = $result->Fetch()) {
			$id = (int)$row['ID'];
			if ($id > 0) {
				$ids[$id] = $id;
			}
		}

		return array_values($ids);
	}

	/**
	 * @param class-string<\Bitrix\Main\ORM\Data\DataManager> $entityClass
	 * @param int[] $ids
	 * @return array<int, array>
	 */
	private function hydrateRowsByIds(string $entityClass, array $ids, array $select, array $cache): array
	{
		if (empty($ids)) {
			return [];
		}

		$result = $entityClass::getList([
			'select' => $select,
			'filter' => ['@ID' => $ids],
			'cache' => $cache,
		]);
		$rowsById = [];
		while ($row = $result->fetch()) {
			$rowsById[(int)$row['ID']] = $row;
		}

		$rows = [];
		foreach ($ids as $id) {
			if (isset($rowsById[$id])) {
				$rows[] = $rowsById[$id];
			}
		}

		return $rows;
	}

	/**
	 * @param \CDBResult|\Bitrix\Main\DB\Result|array $rows
	 * @return \Generator<int, array>
	 */
	private function iterateRows($rows): \Generator
	{
		if (is_array($rows)) {
			yield from $rows;
			return;
		}

		while ($row = $rows->Fetch()) {
			yield $row;
		}
	}

	private function prepareRow(array $row, array $fields): array
	{
		foreach ($row as $fieldName => $fieldValue) {
			if ($fieldName === "ID") {
				continue;
			}

			$row[$fieldName] = $this->getFieldHtml($row, $fields[$fieldName] ?? [], $fieldValue);
			$row["~" . $fieldName] = $fieldValue;
		}

		return $row;
	}

	private function getFieldHtml(array $row, array $arUserField, $value): string
	{
		$html = '';
		if (empty($arUserField["USER_TYPE"]["CLASS_NAME"])) {
			return '&nbsp;';
		}

		/** @see https://dev.1c-bitrix.ru/api_help/iblock/classes/user_properties/GetAdminListViewHTML.php */
		/** @see https://dev.1c-bitrix.ru/api_d7/bitrix/main/userfield/uf-fieldcomponent.php */
		/** @see \Bitrix\Main\UserField\Types\BaseType::getHtml() */
		/** @var \Bitrix\Main\UserField\Types\BaseType $className */
		$className = $arUserField["USER_TYPE"]["CLASS_NAME"];
		if (is_callable([$className, "GetAdminListViewHTML"])) {
			$html = $className::GetAdminListViewHTML(
				$arUserField,
				[
					"NAME"  => "FIELDS[" . $row['ID'] . "][" . $arUserField["FIELD_NAME"] . "]",
					"VALUE" => htmlspecialcharsbx($value)
				]
			);
		}

		return $html != '' ? $html : '&nbsp;';
	}

	private function modifyItem(array &$row): void
	{
		$modifier = $this->arParams['~MODIFY_ITEM'] ?? $this->arParams['MODIFY_ITEM'] ?? null;
		if (empty($modifier)) {
			return;
		}

		$closure = UnserializeClosure($modifier);
		if (is_callable($closure)) {
			$closure($row);
		}
	}
}
