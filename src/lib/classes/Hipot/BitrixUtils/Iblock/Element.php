<?php

namespace Hipot\BitrixUtils\Iblock;

use Bitrix\Iblock\InheritedProperty\ElementTemplates;
use Bitrix\Iblock\InheritedProperty\ElementValues;
use Bitrix\Iblock\PropertyIndex\Manager;
use Bitrix\Iblock\PropertyTable;
use Bitrix\Iblock\PropertyEnumerationTable;
use Bitrix\Iblock\SectionElementTable;
use Bitrix\Iblock\SectionTable;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Error;
use Bitrix\Main\Result;
use Hipot\IbAbstractLayer\IblockElemLinkedChains;
use Hipot\Services\ReferenceDataCache;
use Hipot\Types\UpdateResult;
use Hipot\Utils\UUtils;

use CFile, CIBlockElement, CIBlockProperty, CIBlockPropertyEnum;
use function FormatText;

trait Element
{
	/** Clear after direct enum changes in this request, or between worker jobs. */
	public static function clearPropertyEnumCache(): void
	{
		ReferenceDataCache::clearEnums();
	}

	// region /*********************** iblock elements **************************/

	/**
	 * Добавление элемента в инфоблок, возвращает ошибку либо ID результата, см. return
	 *
	 * @param array $arAddFields массив к добавлению. Свойства добавлять через ключ 'PROPERTY_VALUES'
	 * @param bool $bUpdateSearch = false обновить ли поиск
	 *
	 * @return UpdateResult
	 * @see \CIBlockElement::Add()
	 */
	public static function addElementToDb(array $arAddFields = [], bool $bUpdateSearch = false): UpdateResult
	{
		if (! is_array($arAddFields)) {
			$arAddFields = [];
		}

		$el = new CIBlockElement();
		$ID = $el->Add($arAddFields, false, $bUpdateSearch);

		if ($ID) {
			return new UpdateResult(['RESULT' => $ID, 'STATUS' => UpdateResult::STATUS_OK]);
		}

		$errorTxt = method_exists($el, 'getLastError') ? $el->getLastError() : $el->LAST_ERROR;
		return new UpdateResult(['RESULT' => $errorTxt,	'STATUS' => UpdateResult::STATUS_ERROR]);
	}

	/**
	 * Обновление элемента в инфоблоке, возвращает ошибку либо ID результата, см. return
	 *
	 * @param int   $ID массив к добавлению
	 * @param array $arAddFields массив к добавлению
	 * @param bool  $bUpdateSearch = false обновить ли поиск
	 *
	 * @return \Hipot\Types\UpdateResult ID on success or an error message on failure.
	 * @see \CIBlockElement::Update()
	 */
	public static function updateElementToDb(int $ID, array $arAddFields = [], bool $bUpdateSearch = false): UpdateResult
	{
		if (! is_array($arAddFields)) {
			$arAddFields = [];
		}

		if ($ID <= 0) {
			return new UpdateResult([
				'RESULT' => 'The element ID must be positive.',
				'STATUS' => UpdateResult::STATUS_ERROR,
			]);
		}

		if (isset($arAddFields["PROPERTY_VALUES"])) {
			$PROPS = $arAddFields["PROPERTY_VALUES"];
			unset($arAddFields["PROPERTY_VALUES"]);
		}

		$el 	= new CIBlockElement();
		$bUpd 	= $el->Update($ID, $arAddFields, false, $bUpdateSearch);

		if (isset($PROPS) && $bUpd) {
			$iblockId = self::getElementIblockId($ID);
			CIBlockElement::SetPropertyValuesEx($ID, $iblockId, $PROPS);
			Manager::updateElementIndex($iblockId, $ID);
		}

		if ($bUpd) {
			ReferenceDataCache::forgetElement($ID);
			return new UpdateResult(['RESULT' => $ID, 'STATUS' => UpdateResult::STATUS_OK]);
		}

		$errorTxt = method_exists($el, 'getLastError') ? $el->getLastError() : $el->LAST_ERROR;
		return new UpdateResult(['RESULT' => $errorTxt,	'STATUS' => UpdateResult::STATUS_ERROR]);
	}

	/**
	 * По имени либо получает значение, либо если его нет - добавляет его в справочник.
	 *
	 * @param string $fieldVal = Значение, не может быть пустым (Dr.Pepper)
	 * @param int $iblockId = инентификатор справочника
	 *
	 * @retrun возвращается значение ID значения в справочнике
	 * @return bool|int
	 */
	public static function addToHelperAndReturnElementId(string $fieldVal, int $iblockId)
	{
		if ($iblockId <= 0 || ($fieldVal = trim($fieldVal)) == '') {
			return false;
		}

		$cache = ReferenceDataCache::forIblock($iblockId);

		$cached = $cache->elementId($fieldVal);
		if ($cached !== null) {
			return $cached;
		}

		$checkBase = self::checkElementExistsByNameOrCode($fieldVal, $iblockId, 'name');
		if ($checkBase) {
			return $cache->rememberElement($fieldVal, $checkBase);
		} else {
			$resultAdd = self::addElementToDb([
				'ACTIVE'        => 'Y',
				'NAME'          => $fieldVal,
				'IBLOCK_ID'     => $iblockId,
				'CODE'          => UUtils::TranslitText($fieldVal) . '-' . randString(3)
			]);
			if ($resultAdd->STATUS != UpdateResult::STATUS_OK) {
				return false;
			}
			return $cache->rememberElement($fieldVal, (int)$resultAdd->RESULT);
		}
	}

	/**
	 * Проверить наличие элемента с именем или симв. кодом $field в инфоблоке $iblockId.
	 * Удобно для импортеров.
	 *
	 * !!! Крайне желательно иметь двойной индекс $field / $iblockId в таблице b_iblock_element
	 *
	 * @param string $fieldVal по какому значению ищем
	 * @param int    $iblockId
	 * @param string $fieldType = 'name' тип поля: name|code|xml_id
	 *
	 * @return boolean|integer
	 */
	public static function checkElementExistsByNameOrCode($fieldVal, int $iblockId, string $fieldType = 'name')
	{
		return self::checkExistsByNameOrCode($fieldVal, $iblockId, $fieldType, 'b_iblock_element');
	}

	/**
	 * Получить результат выборки из инфоблока по параметрам
	 *
	 * @param array $arOrder
	 * @param array $arFilter
	 * @param bool $arGroupBy
	 * @param bool $arNavParams
	 * @param array $arSelect
	 * @return \CIBlockResult | int
	 * {@inheritdoc}
	 */
	public static function selectElementsByFilter($arOrder, $arFilter, $arGroupBy = false, $arNavParams = false, $arSelect = [])
	{
		return CIBlockElement::GetList($arOrder, $arFilter, $arGroupBy, $arNavParams, $arSelect);
	}

	/**
	 * Получить массив элементов инфоблока по параметрам (со свойствами)
	 *
	 * @param array $arOrder
	 * @param array $arFilter
	 * @param bool $arGroupBy
	 * @param bool|array $arNavParams
	 * @param array $arSelect
	 * @param bool $SelectAllProps = false
	 * @param bool $OnlyPropsValue = true
	 * @param bool $bSelectChains = false
	 * @param int $selectChainsDepth = IblockElemLinkedChains::DEFAULT_SELECT_LEVEL
	 * @param bool $returnOneIfOnlyOneSelected = true
	 * @return array|int
	 */
	public static function selectElementsByFilterArray($arOrder, $arFilter, $arGroupBy = false, $arNavParams = false,
	                                                   $arSelect = [], $SelectAllProps = false, $OnlyPropsValue = true,
	                                                   bool $bSelectChains = false, int $selectChainsDepth = IblockElemLinkedChains::DEFAULT_SELECT_LEVEL,
	                                                   bool $returnOneIfOnlyOneSelected = true): array|int
	{
		if (! in_array('IBLOCK_ID', $arSelect, false)) {
			$arSelect[] = 'IBLOCK_ID';
		}
		if (! in_array('ID', $arSelect, false)) {
			$arSelect[] = 'ID';
		}

		$obChainBuilder = null;
		if ($bSelectChains) {
			$obChainBuilder = new IblockElemLinkedChains();
			$OnlyPropsValue = false;
		}

		$arResult = [];
		$rsItems = self::selectElementsByFilter($arOrder, $arFilter, $arGroupBy, $arNavParams, $arSelect);
		if (! is_object($rsItems)) {
			return $rsItems;
		}
		$items = self::iterateElementRows($rsItems);
		if ($SelectAllProps === true) {
			$items = self::withElementProperties($items, $OnlyPropsValue, $obChainBuilder, $selectChainsDepth);
		}
		foreach ($items as $item) {
			$arResult[] = $item;
		}
		if ($returnOneIfOnlyOneSelected && count($arResult) == 1) {
			$arResult = current($arResult);
		}

		unset($obChainBuilder);

		return $arResult;
	}

	protected static function iterateElementRows($result): \Generator
	{
		while ($row = $result->GetNext()) {
			yield $row;
		}
	}

	/** Дополняет строки GetNext() свойствами, сохраняя порядок и повторы ID. */
	public static function withElementProperties(
		iterable $items,
		bool $onlyValue = false,
		?IblockElemLinkedChains $builder = null,
		int $depth = IblockElemLinkedChains::DEFAULT_SELECT_LEVEL,
	): \Generator {
		$context = new PropertyLoadContext();
		$batch = [];
		$index = 0;
		foreach ($items as $item) {
			$batch[$index++] = $item;
			if (count($batch) === $context->batchSize) {
				yield from self::loadPropertyBatch($batch, $context, $onlyValue, $builder, $depth);
				$batch = [];
			}
		}
		yield from self::loadPropertyBatch($batch, $context, $onlyValue, $builder, $depth);
	}

	protected static function loadPropertyBatch(
		array $items,
		PropertyLoadContext $context,
		bool $onlyValue = false,
		?IblockElemLinkedChains $builder = null,
		int $depth = IblockElemLinkedChains::DEFAULT_SELECT_LEVEL,
	): \Generator {
		$groups = [];
		foreach ($items as $item) {
			$id = (int)$item['ID'];
			$groups[(int)$item['IBLOCK_ID']][$id] = $id;
		}

		$properties = [];
		foreach ($groups as $iblockId => $ids) {
			if (count($ids) === 1 || $iblockId <= 0) {
				foreach ($ids as $id) {
					$properties[$id] = self::selectElementProperties($id, $iblockId, $onlyValue);
				}
				continue;
			}

			foreach (self::propertyRows($iblockId, array_values($ids), $context) as $id => $rows) {
				$properties[$id] = self::formatPropertyRows($rows, $onlyValue, null, $depth);
			}
		}
		if ($builder && !$onlyValue) {
			$builder->attachChainsWithContext($properties, $depth, $context);
		}
		foreach ($items as $index => $item) {
			$item['PROPERTIES'] = $properties[(int)$item['ID']] ?? [];
			yield $index => $item;
		}
	}

	private static function propertyRows(int $iblockId, array $ids, PropertyLoadContext $context): \Generator
	{
		[$definitions, $groups, $lists] = $context->metadata($iblockId);

		$values = [];
		foreach ($groups as $active => $propertyIds) {
			$part = [];
			$filter = ['ACTIVE' => $active];
			if ($lists) {
				$filter['ID'] = $propertyIds;
			}
			CIBlockElement::GetPropertyValuesArray(
				$part,
				$iblockId,
				['ID' => $ids],
				$filter,
				['GET_RAW_DATA' => 'Y', 'USE_PROPERTY_ID' => 'Y', 'PROPERTY_FIELDS' => ['ID']],
			);
			foreach ($part as $id => $fields) {
				$values[$id] = ($values[$id] ?? []) + $fields;
			}
		}

		if ($lists) {
			self::appendListValues($values, $iblockId, $ids, $lists, $context);
		}
		foreach ($values as $id => $fields) {
			yield $id => self::expandPropertyRows($definitions, $fields);
		}
	}

	/** @param array<int, bool> $lists ID свойства => множественность */
	private static function appendListValues(array &$values, int $iblockId, array $ids, array $lists, PropertyLoadContext $context): void
	{
		$result = CIBlockElement::GetPropertyValues($iblockId, ['ID' => $ids], true, ['ID' => array_keys($lists)]);
		$raw = $enumIds = [];
		while ($row = $result->Fetch()) {
			foreach ($lists as $propertyId => $multiple) {
				$value = $row[$propertyId] ?? null;
				if ($value === null || $value === false || $value === '' || $value === []) {
					continue;
				}
				$raw[$row['IBLOCK_ELEMENT_ID']][$propertyId] = [
					'VALUE_ENUM_ID'     => $value,
					'PROPERTY_VALUE_ID' => $row['PROPERTY_VALUE_ID'][$propertyId] ?? null,
					'DESCRIPTION'       => $row['DESCRIPTION'][$propertyId] ?? null,
				];
				foreach ($multiple ? $value : [$value] as $id) {
					$enumIds[(int)$id] = (int)$id;
				}
			}
		}
		$enums = $context->enums($enumIds);

		$extended = CIBlockElement::GetIBVersion($iblockId) == 2;
		foreach ($raw as $elementId => $fields) {
			foreach ($fields as $propertyId => $field) {
				$options = $enums[$propertyId] ?? [];
				if ($lists[$propertyId]) {
					$field = self::resolveMultipleList($field, $options);
				} else {
					$enum = $options[$field['VALUE_ENUM_ID']] ?? [];
					$field['PROPERTY_VALUE_ID'] ??= $extended ? "$elementId:$propertyId" : null;
					$field['VALUE_ENUM'] = $enum['VALUE'] ?? ($extended ? '' : null);
					$field['VALUE_XML_ID'] = $enum['XML_ID'] ?? null;
					$field['VALUE_SORT'] = $enum['SORT'] ?? null;
				}
				$values[$elementId][$propertyId] = $field;
			}
		}
	}

	private static function resolveMultipleList(array $field, array $options): array
	{
		$resolved = [];
		foreach ($field['VALUE_ENUM_ID'] as $index => $id) {
			if (!isset($options[$id])) {
				continue;
			}
			$enum = $options[$id];
			$resolved['VALUE_ENUM_ID'][] = $enum['ID'];
			$resolved['VALUE_ENUM'][] = $enum['VALUE'];
			$resolved['VALUE_XML_ID'][] = $enum['XML_ID'];
			$resolved['VALUE_SORT'][] = $enum['SORT'];
			$resolved['PROPERTY_VALUE_ID'][] = $field['PROPERTY_VALUE_ID'][$index] ?? null;
			$resolved['DESCRIPTION'][] = $field['DESCRIPTION'][$index] ?? null;
		}
		// Как в GetPropertyValuesArray, при отсутствии всех вариантов сохраняем исходные ID.
		return $resolved ?: $field;
	}

	private static function expandPropertyRows(array $definitions, array $fields): \Generator
	{
		foreach ($definitions as $id => $property) {
			$field = $fields[$id] ?? [];
			$multiple = $property['MULTIPLE'] === 'Y';
			$list = $property['PROPERTY_TYPE'] === PropertyTable::TYPE_LIST;
			$values = $field[$list ? 'VALUE_ENUM_ID' : 'VALUE'] ?? null;
			if ($values === null || $values === false || $values === '') {
				continue;
			}
			if ($multiple && $list) {
				// Пакетный API сортирует варианты по SORT и подписи, GetProperty читает строки привязок.
				$order = $field['PROPERTY_VALUE_ID'];
				asort($order, SORT_NUMERIC);
				$values = array_replace($order, $values);
			}
			foreach ($multiple ? $values : [$values] as $index => $value) {
				$row = $property;
				$row['PROPERTY_VALUE_ID'] = $multiple ? ($field['PROPERTY_VALUE_ID'][$index] ?? null) : $field['PROPERTY_VALUE_ID'];
				$row['VALUE'] = $value;
				foreach (['DESCRIPTION', 'VALUE_ENUM', 'VALUE_XML_ID', 'VALUE_SORT'] as $key) {
					$row[$key] = $multiple ? ($field[$key][$index] ?? null) : ($field[$key] ?? null);
				}
				yield $row;
			}
		}
	}

	/**
	 * Получить свойства элемента инфоблока
	 *
	 * @param int  $ID элемент инфоблока
	 * @param int  $IBLOCK_ID = 0 код инфоблока, если не указан, то будет выбран (желательно указывать для быстродействия!)
	 * @param bool $onlyValue = false возвращать только значение свойства
	 * @param array $exFilter = [] дополнительный фильтр при выборке свойств через CIBlockElement::GetProperty()
	 * @param null | \Hipot\IbAbstractLayer\IblockElemLinkedChains $obChainBuilder = null
	 * @param int $selectChainsDepth = 3 глубина вложенности выборки вложенных свойств
	 * @param bool $initializeChainBuilder инициализировать глубину перед выборкой корневого свойства связи
	 *
	 * @return array | bool
	 */
	public static function selectElementProperties($ID, $IBLOCK_ID = 0, $onlyValue = false, $exFilter = [],
	                                               $obChainBuilder = null, int $selectChainsDepth = IblockElemLinkedChains::DEFAULT_SELECT_LEVEL,
	                                               bool $initializeChainBuilder = true)
	{
		$IBLOCK_ID	= (int)$IBLOCK_ID;
		$ID			= (int)$ID;
		if ($ID <= 0) {
			return false;
		}

		if ($IBLOCK_ID <= 0) {
			$IBLOCK_ID = self::getElementIblockId($ID);
			if (! $IBLOCK_ID) {
				return false;
			}
		}

		$arFilter = ["EMPTY" => "N"];
		foreach ($exFilter as $fieldName => $filterValue) {
			$arFilter[$fieldName] = $filterValue;
		}
		$db_props = CIBlockElement::GetProperty($IBLOCK_ID, $ID, ["sort" => "asc"], $arFilter);
		if ($obChainBuilder instanceof IblockElemLinkedChains && $initializeChainBuilder && !$onlyValue) {
			$properties = [$ID => self::formatPropertyRows(self::fetchPropertyRows($db_props), false, null, $selectChainsDepth)];
			$obChainBuilder->attachChains($properties, $selectChainsDepth);
			return $properties[$ID];
		}
		return self::formatPropertyRows(self::fetchPropertyRows($db_props), $onlyValue, $obChainBuilder, $selectChainsDepth, $initializeChainBuilder);
	}

	private static function fetchPropertyRows($db_props): \Generator
	{
		while ($ar_props = $db_props->Fetch()) {
			yield $ar_props;
		}
	}

	private static function formatPropertyRows(iterable $rows, $onlyValue, $obChainBuilder, int $selectChainsDepth, bool $initializeChainBuilder = true): array
	{
		$PROPERTIES = [];
		foreach ($rows as $ar_props) {
			// довыборка цепочек глубиной 3, магия цепочек в ключе CHAIN
			if (is_object($obChainBuilder) && $ar_props['PROPERTY_TYPE'] == PropertyTable::TYPE_ELEMENT) {
				if ($initializeChainBuilder) {
					$obChainBuilder->init($selectChainsDepth);
				}
				$ar_props['CHAIN'] = $obChainBuilder->getChains_r($ar_props['VALUE']);
			}

			if (trim($ar_props['CODE']) == '') {
				$ar_props['CODE'] = $ar_props['ID'];
			}
			if ($ar_props['PROPERTY_TYPE'] == PropertyTable::TYPE_STRING && isset($ar_props['VALUE']['TEXT'], $ar_props['VALUE']['TYPE'])) {
				$ar_props['VALUE']['TEXT'] = FormatText($ar_props['VALUE']['TEXT'], $ar_props['VALUE']['TYPE']);
			}
			if ($ar_props['PROPERTY_TYPE'] == PropertyTable::TYPE_FILE) {
				$ar_props['FILE_PARAMS'] = CFile::GetFileArray($ar_props['VALUE']);
			}

			if ($ar_props['MULTIPLE'] == "Y") {
				$PROPERTIES[ $ar_props['CODE'] ][]	= ($onlyValue) ? $ar_props['VALUE'] : $ar_props;
			} else {
				$PROPERTIES[ $ar_props['CODE'] ]	= ($onlyValue) ? $ar_props['VALUE'] : $ar_props;
			}
		}
		return $PROPERTIES;
	}

	/**
	 * Получить инфоблок элемента
	 *
	 * @param int $elementId код элемента
	 *
	 * @return int ID инфоблока или 0, если элемент не найден.
	 */
	public static function getElementIblockId(int $elementId): int
	{
		return (int)CIBlockElement::GetIBlockByID($elementId);
	}

	/**
	 * Returns sections directly assigned to an element.
	 *
	 * Bindings created by section-link properties are not element section membership and are omitted.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function getElementSections(int $elementId): array
	{
		if ($elementId <= 0) {
			return [];
		}

		$bindings = SectionElementTable::query()
			->setSelect(['IBLOCK_SECTION_ID'])
			->where('IBLOCK_ELEMENT_ID', $elementId)
			->whereNull('ADDITIONAL_PROPERTY_ID')
			->fetchAll();
		$sectionIds = array_values(array_unique(array_filter(
			array_map(static fn(array $binding): int => (int)$binding['IBLOCK_SECTION_ID'], $bindings),
			static fn(int $sectionId): bool => $sectionId > 0,
		)));
		if ($sectionIds === []) {
			return [];
		}

		$sections = SectionTable::query()
			->setSelect([
				'ID', 'IBLOCK_ID', 'IBLOCK_SECTION_ID', 'NAME', 'CODE', 'XML_ID',
				'ACTIVE', 'GLOBAL_ACTIVE', 'SORT', 'DEPTH_LEVEL', 'LEFT_MARGIN', 'RIGHT_MARGIN',
			])
			->whereIn('ID', $sectionIds)
			->setOrder(['SORT' => 'ASC', 'ID' => 'ASC'])
			->fetchAll();

		foreach ($sections as &$section) {
			$section['ID'] = (int)$section['ID'];
			$section['IBLOCK_ID'] = (int)$section['IBLOCK_ID'];
			$section['IBLOCK_SECTION_ID'] = ($section['IBLOCK_SECTION_ID'] ?? null) !== null
				? (int)$section['IBLOCK_SECTION_ID']
				: null;
			$section['SORT'] = (int)$section['SORT'];
			$section['DEPTH_LEVEL'] = (int)$section['DEPTH_LEVEL'];
			$section['LEFT_MARGIN'] = (int)$section['LEFT_MARGIN'];
			$section['RIGHT_MARGIN'] = (int)$section['RIGHT_MARGIN'];
		}
		unset($section);

		return $sections;
	}

	/**
	 * Returns one root-to-section ID path for each direct section binding of an element.
	 *
	 * @return list<list<int>>
	 */
	public static function getElementSectionPaths(int $elementId): array
	{
		$paths = [];
		foreach (self::getElementSections($elementId) as $section) {
			$ancestors = SectionTable::query()
				->setSelect(['ID'])
				->where('IBLOCK_ID', $section['IBLOCK_ID'])
				->where('LEFT_MARGIN', '<=', $section['LEFT_MARGIN'])
				->where('RIGHT_MARGIN', '>=', $section['RIGHT_MARGIN'])
				->setOrder(['DEPTH_LEVEL' => 'ASC', 'ID' => 'ASC'])
				->fetchAll();

			$paths[] = array_map(
				static fn(array $ancestor): int => (int)$ancestor['ID'],
				$ancestors,
			);
		}

		return $paths;
	}

	/**
	 * Выбрать следующие/предыдущие $cntSelect штук относительно $elId
	 *
	 * @param int        $ELEMENT_ID относительно какого элемента выбрать след/предыдущие $cntSelect штук
	 * @param array      $rowSort = array('sort' => 'asc') сортировка ряда след./пред.
	 * @param array      $prevNextSelect = array('ID', 'NAME', 'DETAIL_PAGE_URL', 'DATE_ACTIVE_FROM') -
	 *                               какие поля выбрать у след./пред. элементов. Дополнительно еще выбирается
	 *                               стандартные поля ID, NAME, DETAIL_PAGE_URL и DATE_ACTIVE_FROM.
	 * @param array      $dopFilter = array('ACTIVE' => 'Y') дополнительный фильтр при выборке.
	 *                               Помимо указанных значений всегда передается IBLOCK_ID указанного элемента $elId
	 *
	 * @param int $cntSelect = 1 по скольку элементов справа и слева выбрать
	 *
	 * @return array{CURRENT?: array, PREV_NEXT?: array, PREV?: list<array>, NEXT?: list<array>}|false
	 */
	public static function getNextPrevElementsByElementId(int $ELEMENT_ID, $rowSort = [], $prevNextSelect = [], $dopFilter = ['ACTIVE' => 'Y'], $cntSelect = 1)
	{
		$ELEMENT_ID = (int)$ELEMENT_ID;
		if ($ELEMENT_ID <= 0) {
			return false;
		}

		$IBLOCK_ID = self::getElementIblockId($ELEMENT_ID);
		if (! $IBLOCK_ID) {
			return false;
		}

		$arSort   = ['SORT' => 'ASC'];
		if (!empty( $rowSort )) {
			$arSort = $rowSort;
		}
		$arFields = ['ID', 'NAME', 'DETAIL_PAGE_URL', 'DATE_ACTIVE_FROM'];
		if ($prevNextSelect) {
			$arFields = array_merge($arFields, $prevNextSelect);
		}
		$arFilter = [
			'IBLOCK_ID' => (int)$IBLOCK_ID,
		];
		if ($dopFilter) {
			$arFilter = array_merge($arFilter, $dopFilter);
		}
		$arNavStartParams = [
			'nElementID' => $ELEMENT_ID
		];
		if ($cntSelect) {
			$arNavStartParams['nPageSize'] = (int)$cntSelect;
		}

		$rsList = CIBlockElement::GetList($arSort, $arFilter, false, $arNavStartParams, $arFields);

		$arResult = [];
		while ($arItem = $rsList->GetNext()) {
			if ($arItem['ID'] != $ELEMENT_ID) {
				$arResult['PREV_NEXT'][$arItem['RANK']] = $arItem;
			} else {
				$arResult['CURRENT'] = $arItem;
			}
		}
		if (!isset($arResult['CURRENT'])) {
			return [];
		}
		foreach ($arResult['PREV_NEXT'] ?? [] as $key => $val) {
			if ($key < $arResult['CURRENT']['RANK']) {
				$arResult['PREV'][] = $val;
			}
			if ($key > $arResult['CURRENT']['RANK']) {
				$arResult['NEXT'][] = $val;
			}
		}
		return $arResult;
	}

	/**
	 * Установить секцию у элемента
	 *
	 * @param int $elId
	 * @param int $sectionId
	 *
	 * @return bool
	 */
	public static function setGroupToElement(int $elId, int $sectionId): bool
	{
		if ($elId <= 0 || $sectionId <= 0) {
			return false;
		}

		$db_old_groups = CIBlockElement::GetElementGroups($elId, true);
		$ar_new_groups = [$sectionId];
		while ($ar_group = $db_old_groups->Fetch()) {
			$ar_new_groups[] = $ar_group["ID"];
		}
		CIBlockElement::SetElementSection($elId, $ar_new_groups);
		return true;
	}

	// endregion

	// region /*********************** iblock elements properties **************************/

	/**
	 * Получить варианты значения выпадающего списка
	 *
	 * @param string|int $propCode
	 * @param array      $arFilterEx [] фильтр по выборке вариантов
	 * @param array      $aSort ["DEF" => "DESC", "SORT" => "ASC"]
	 * @param bool       $indexed
	 *
	 * @return array
	 */
	public static function selectPropertyEnumArray(string|int $propCode, array $arFilterEx = [], array $aSort = ["DEF" => "DESC", "SORT" => "ASC"], bool $indexed = true): array
	{
		if (trim($propCode) == '') {
			return [];
		}

		$arFilter = [];
		if (is_numeric($propCode)) {
			$arFilter['PROPERTY_ID']    = (int)$propCode;
		} else {
			$arFilter['PROPERTY_CODE']	= $propCode;
		}
		foreach ($arFilterEx as $f => $filter) {
			$arFilter[ $f ] = $filter;
		}

		$arRes = [];
		$property_enums = CIBlockPropertyEnum::GetList($aSort, $arFilter);
		while ($enum_fields = $property_enums->GetNext()) {
			if ($indexed) {
				$arRes[ $enum_fields['ID'] ] = $enum_fields;
			} else {
				$arRes[] = $enum_fields;
			}
		}
		return $arRes;
	}

	/**
	 * Returns the enum value ID by its XML_ID.
	 *
	 * A null XML_ID selects the default enum value.
	 */
	public static function getEnumIdByXmlId(int $iblockId, ?string $xmlId, string $propertyCode): ?int
	{
		$enum = self::findPropertyEnum($iblockId, $propertyCode, xmlId: $xmlId);
		$id = (int)($enum['ID'] ?? 0);

		return $id > 0 ? $id : null;
	}

	/**
	 * Returns the enum XML_ID by its ID.
	 *
	 * A null ID selects the default enum value.
	 */
	public static function getEnumXmlIdById(int $iblockId, ?int $id, string $propertyCode): ?string
	{
		$enum = self::findPropertyEnum($iblockId, $propertyCode, id: $id);
		if (!array_key_exists('XML_ID', $enum ?? [])) {
			return null;
		}

		return (string)$enum['XML_ID'];
	}

	/**
	 * Returns the enum display value by its XML_ID.
	 *
	 * A null XML_ID selects the default enum value.
	 */
	public static function getEnumValueByXmlId(int $iblockId, ?string $xmlId, string $propertyCode): ?string
	{
		$enum = self::findPropertyEnum($iblockId, $propertyCode, xmlId: $xmlId);
		if (!array_key_exists('VALUE', $enum ?? [])) {
			return null;
		}

		return (string)$enum['VALUE'];
	}

	/**
	 * Sets a single list property by enum XML_ID. A null XML_ID clears the property.
	 */
	public static function setEnumPropertyByXmlId(
		int $elementId,
		int $iblockId,
		string $propertyCode,
		?string $xmlId,
	): Result {
		$result = new Result();
		$propertyCode = trim($propertyCode);
		$xmlId = $xmlId !== null ? trim($xmlId) : null;
		if ($elementId <= 0 || $iblockId <= 0 || $propertyCode === '' || $xmlId === '') {
			return $result->addError(new Error(
				'Element ID, iblock ID, property code and enum XML_ID must be valid.',
				'INVALID_ENUM_PROPERTY_ARGUMENT',
			));
		}

		$actualIblockId = self::getElementIblockId($elementId);
		if ($actualIblockId <= 0) {
			return $result->addError(new Error('Iblock element was not found.', 'IBLOCK_ELEMENT_NOT_FOUND'));
		}
		if ($actualIblockId !== $iblockId) {
			return $result->addError(new Error(
				'The element does not belong to the supplied iblock.',
				'IBLOCK_ELEMENT_MISMATCH',
			));
		}

		$enumId = null;
		if ($xmlId !== null) {
			$enumId = self::getEnumIdByXmlId($iblockId, $xmlId, $propertyCode);
			if ($enumId === null) {
				return $result->addError(new Error('Enum value was not found.', 'IBLOCK_ENUM_VALUE_NOT_FOUND'));
			}
		}

		CIBlockElement::SetPropertyValuesEx($elementId, $iblockId, [
			$propertyCode => $enumId ?? false,
		]);
		$result->setData([
			'elementId' => $elementId,
			'propertyCode' => $propertyCode,
			'enumId' => $enumId,
		]);

		return $result;
	}

	/** @return array<string, mixed>|null */
	private static function findPropertyEnum(
		int $iblockId,
		string $propertyCode,
		?int $id = null,
		?string $xmlId = null,
	): ?array {
		$propertyCode = trim($propertyCode);
		if ($iblockId <= 0 || $propertyCode === '') {
			return null;
		}
		if ($id !== null && $id <= 0) {
			return null;
		}
		if ($xmlId !== null && trim($xmlId) === '') {
			return null;
		}
		if ($xmlId !== null) {
			$xmlId = trim($xmlId);
		}

		$cache = ReferenceDataCache::forIblock($iblockId);
		if (!isset($cache->enums[$propertyCode])) {
			$rows = PropertyEnumerationTable::query()
				->setSelect(['ID', 'PROPERTY_ID', 'XML_ID', 'VALUE', 'DEF', 'SORT'])
				->where('PROPERTY.IBLOCK_ID', $iblockId)
				->where('PROPERTY.CODE', $propertyCode)
				->setOrder(['DEF' => 'DESC', 'SORT' => 'ASC', 'ID' => 'ASC'])
				->setCacheTtl(self::CACHE_TTL)
				->cacheJoins(true)
				->fetchAll();
			$map = [
				'byId'    => [],
				'byXmlId' => [],
				'default' => null,
			];
			foreach ($rows as $row) {
				$row['ID'] = (int)$row['ID'];
				$map['byId'][$row['ID']] = $row;
				// Preserve the first match in the established DEF/SORT/ID order.
				$map['byXmlId'][(string)$row['XML_ID']] ??= $row;
				if ($row['DEF'] === 'Y') {
					$map['default'] ??= $row;
				}
			}
			$cache->enums[$propertyCode] = $map;
		}

		$map = $cache->enums[$propertyCode];
		if ($id !== null) {
			return $map['byId'][$id] ?? null;
		}
		if ($xmlId !== null) {
			return $map['byXmlId'][$xmlId] ?? null;
		}
		return $map['default'];
	}

	/**
	 * Вернуть атрибуты товара из множественного свойства 1с
	 * @param array $propCml2Value
	 * @return array
	 */
	public static function returnCml2AttributesFromPropVal(array $propCml2Value): array
	{
		$attr = [];
		foreach ($propCml2Value as $propertyValue) {
			if (trim($propertyValue['VALUE']) == '') {
				continue;
			}
			$attr[ trim($propertyValue['DESCRIPTION']) ] = trim($propertyValue['VALUE']);
		}
		return $attr;
	}

	/**
	 * Выборка ID-значения списочного свойства из инфоблока и значения
	 *
	 * @param string $propCode код списочного свойства
	 * @param int    $iblockId
	 * @param string $val искомое значение в списочном свойстве
	 *
	 * @return false|int
	 */
	public static function checkExistsEnumByVal(string $propCode, int $iblockId, $val)
	{
		$val = trim((string)$val);
		if ($val == '') {
			return false;
		}

		$cache = ReferenceDataCache::forIblock($iblockId);
		if (!isset($cache->labels[$propCode])) {
			$property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'CODE' => $propCode])->Fetch();
			if (!$property) {
				return false;
			}

			$values = [];
			foreach (self::selectPropertyEnumArray((int)$property['ID']) as $enumValue) {
				$values[trim($enumValue['VALUE'])] = $enumValue['ID'];
			}
			$cache->labels[$propCode] = ['id' => (int)$property['ID'], 'values' => $values];
		}

		$list =& $cache->labels[$propCode];
		if (isset($list['values'][$val])) {
			return (int)$list['values'][$val];
		}

		$enumId = CIBlockPropertyEnum::Add([
			'PROPERTY_ID' => $list['id'],
			'VALUE'       => $val,
			'SORT'        => 10 + count($list['values']) * 10,
		]);
		if (!$enumId) {
			return false;
		}

		$list['values'][$val] = (int)$enumId;
		unset($cache->enums[$propCode]);
		return (int)$enumId;
	}

	/**
	 * Добавляет фотки из ссылок, во множественное свойство типа файл
	 *
	 * @param int    $ID
	 * @param int    $IBLOCK_ID ID
	 * @param array  $arFiles Массив файлов в виде ['link.png'=>'description']
	 * @param string $prop_code Код свойства
	 *
	 * @return bool|string
	 */
	public function addMultipleFileValue(int $ID, int $IBLOCK_ID, $arFiles = [], string $prop_code = '')
	{
		$result = true;
		$filePropertyValues = [];

		$propertyQueryResult = CIBlockElement::GetProperty($IBLOCK_ID, $ID, ['sort', 'asc'], [
			'CODE'  => $prop_code,
			'EMPTY' => 'N'
		]);
		while ($arPr = $propertyQueryResult->GetNext()) {
			$far = CFile::GetFileArray($arPr['VALUE']);
			$far = CFile::MakeFileArray($far['SRC']);
			$filePropertyValues[] = [
				'VALUE' => $far,
				'DESCRIPTION' => $arPr['DESCRIPTION']
			];
		}
		foreach ($arFiles as $l => $d) {
			$art = false;
			$gn = 0;
			while ($gn < 10 && (!$art || $art['type'] === 'unknown')) {
				$gn++;
				$art = CFile::MakeFileArray($l);
			}
			if (!empty($art['tmp_name'])) {
				$filePropertyValues[] = [
					'VALUE' => $art,
					'DESCRIPTION' => $d
				];
			} else {
				$result = 'partial';
			}
		}
		CIBlockElement::SetPropertyValuesEx($ID, $IBLOCK_ID, [
			$prop_code => $filePropertyValues
		]);
		return $result;
	}

	public static function checkPropertyExistsByNameOrCode($fieldVal, int $iblockId, $fieldType = 'name')
	{
		return self::checkExistsByNameOrCode($fieldVal, $iblockId, $fieldType, 'b_iblock_property');
	}
	// endregion

	// region /*********************** seo values **************************/

	/**
	 * Получить новое сео у элемента
	 *
	 * @param int $IBLOCK_ID
	 * @param int $ID
	 *
	 * @return array
	 */
	public static function returnSeoValues(int $IBLOCK_ID, int $ID): array
	{
		return (new ElementValues($IBLOCK_ID, $ID))->getValues();
	}

	/**
	 * Установить новое сео у элементов
	 *
	 * @param int   $IBLOCK_ID
	 * @param int   $ID
	 * @param array{'ELEMENT_META_DESCRIPTION':string, 'ELEMENT_META_TITLE':string, 'ELEMENT_META_KEYWORDS':string} $arTemplates	 *
	 * @throws \Bitrix\Main\ArgumentException
	 */
	public static function setSeoValues(int $IBLOCK_ID, int $ID, array $arTemplates = []): void
	{
		$ipropTemplates = new ElementTemplates($IBLOCK_ID, $ID);
		$ipropTemplates->set($arTemplates);
	}

	// endregion

	/**
	 * Add Hermitage button links for element.
	 *
	 * @param array &$element			Element data.
	 *
	 * @return void
	 */
	public static function setElementPanelButtons(array &$element): void
	{
		$buttons = \CIBlock::GetPanelButtons(
			$element['IBLOCK_ID'],
			$element['ID'],
			$element['IBLOCK_SECTION_ID'],
			['SECTION_BUTTONS' => false, 'SESSID' => false, 'CATALOG' => true]
		);
		$element['EDIT_LINK'] = $buttons['edit']['edit_element']['ACTION_URL'];
		$element['DELETE_LINK'] = $buttons['edit']['delete_element']['ACTION_URL'];
	}

	/**
	 * Получить минимальную цену из $priceCodes у элемента $element.
	 * Чтобы максимально сократить число запросов - передавать уже выбранный элемент с полями: ID, IBLOCK_ID, 'PRICE_*', 'CURRENCY_*'
	 *
	 * @param array{'ID': int, 'IBLOCK_ID': int} &$element У элемента заполняются массивы с ценами 'PRICES', 'MIN_PRICE' и данными по каталогу 'PRICE_*', 'CURRENCY_*'
	 * @param array             $priceCodes = ['BASE']
	 * @param bool              $bVATInclude = true
	 *
	 * @return array{'DISCOUNT_VALUE':float, 'VALUE':float, 'PRINT_VALUE':string, 'PRINT_DISCOUNT_VALUE':string, 'CURRENCY':string}
	 */
	public static function getElementMinPrice(array &$element, array $priceCodes = ['BASE'], bool $bVATInclude = true): array
	{
		$element['ID'] = (int)$element['ID'];

		if ($element['ID'] <= 0) {
			throw new \InvalidArgumentException("Hasn't ID on element param: " . print_r($element, true));
		}
		if (count($priceCodes) <= 0) {
			throw new \InvalidArgumentException("Hasn't priceCodes param: " . print_r($priceCodes, true));
		}

		if ((int)($element['IBLOCK_ID'] ?? 0) <= 0) {
			$element['IBLOCK_ID'] = self::getElementIblockId($element['ID']);
		}

		$cache = ReferenceDataCache::forIblock((int)$element['IBLOCK_ID']);
		$prices = $cache->prices($priceCodes, static fn() => \CIBlockPriceTools::GetCatalogPrices(
			$element['IBLOCK_ID'], $priceCodes
		));

		$bNeedSelect = false;
		$arSelect = ['ID', 'IBLOCK_ID'];
		foreach ($prices as $value) {
			$arSelect[] = $value['SELECT'];
			$catalogPriceValue = 'PRICE_'.$value['ID'];
			$catalogCurrencyValue = 'CURRENCY_'.$value['ID'];
			if (!isset($element[$catalogPriceValue], $element[$catalogCurrencyValue])) {
				$bNeedSelect = true;
			}
		}

		if ($bNeedSelect) {
			$element = (array)self::selectElementsByFilterArray(['ID' => 'ASC'], [
				'ID'        => $element['ID'],
				'IBLOCK_ID' => $element['IBLOCK_ID']
			], false, false, $arSelect);
		}

		$element['PRICES'] = \CIBlockPriceTools::GetItemPrices(
			$element['IBLOCK_ID'],
			$prices,
			$element,
			$bVATInclude,
			['CURRENCY_ID' => Option::get("sale", "default_currency", "RUB")]
		);
		unset($element['MIN_PRICE']);
		$minPrice = \CIBlockPriceTools::getMinPriceFromList($element['PRICES']);
		if (is_array($minPrice)) {
			$element['MIN_PRICE'] = $minPrice;
		}

		return $minPrice ?: [];
	}

	/**
	 * @param \CBitrixComponent $component
	 * @param array{'IBLOCK_ID':int, 'SECTION_ID':int} $arResult
	 *
	 * @return void
	 */
	public static function addComponentPanelButtons(\CBitrixComponent $component, array $arResult): void
	{
		UUtils::setComponentEdit($component, $arResult, ['SECTION_BUTTONS' => false]);
	}
}
