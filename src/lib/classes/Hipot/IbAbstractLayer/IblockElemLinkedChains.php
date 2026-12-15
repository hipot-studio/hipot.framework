<?php
/**
 * Abstract Layer - Подсказки на выборки CIBlockElement::GetList()<br>
 * точка входа в данный функционал и максимальные утилиты для инфоблока
 *
 * @version 3.4 beta
 * @author hipot <hipot at ya dot ru>
 */
namespace Hipot\IbAbstractLayer;

use Hipot\BitrixUtils\Iblock\PropertyLoadContext;
use Hipot\IbAbstractLayer\Types\IblockElementItem,
	Hipot\BitrixUtils\Iblock,
	Hipot\Types\Collection\Collection;

/**
 * Класс для работы с получением цепочек связанных элементов (через свойства привязка к элементам),
 * закрывает кольцевые цепочки
 *
 * Также для всей магии фреймфорка hipot для работы с инфоблоками
 *
 * @example
 * if ($arProps['series']['PROPERTY_TYPE'] == "E") {
 *		$obChainBuilder = new IblockElemLinkedChains();
 *		$obChainBuilder->init(2);
 *		$arProps['series']['CHAIN'] = $obChainBuilder->getChains_r($arProps['series']['VALUE']);
 * }
 */
final class IblockElemLinkedChains extends Iblock
{
	public const int DEFAULT_SELECT_LEVEL = 3;

	private int $maxLevel = self::DEFAULT_SELECT_LEVEL;

	/** Исходные строки без CHAIN по набору полей и ID. false означает отсутствующий элемент. */
	private array $nodes = [];

	public function __construct()
	{
		// Построитель не требует результата выборки для конструктора _CIBElement.
	}

	public function init(int $maxLevel = self::DEFAULT_SELECT_LEVEL): void
	{
		$this->maxLevel = $maxLevel;
	}

	/** Дополнительные поля выбираются только для корня. */
	public function getChains_r(int $elementId, array $arSelect = [])
	{
		if ($this->maxLevel <= 0 || $elementId === 0) {
			return null;
		}
		$this->preload([$elementId], $this->maxLevel, new PropertyLoadContext(), $arSelect);
		$memo = [];
		return $this->assemble($elementId, $elementId, $this->maxLevel, $memo, $arSelect);
	}

	/**
	 * Пакетный аналог getChains_r(). Сохраняет ключи, порядок и повторы входного массива.
	 * @param array<array-key, int|string> $ids Целые ID или их десятичная запись.
	 * @return array<array-key, array|false|null>
	 */
	public function getChainsByIds(array $ids, array $arSelect = []): array
	{
		$normalized = $roots = [];
		foreach ($ids as $key => $id) {
			if (is_string($id) && preg_match('/^(-?)0*([0-9]+)$/D', $id, $parts)) {
				$id = filter_var($parts[1] . $parts[2], FILTER_VALIDATE_INT);
			}
			if (!is_int($id)) {
				throw new \InvalidArgumentException('Ожидается целочисленный ID элемента');
			}
			$normalized[$key] = $id;
			$roots[$id] = $id;
		}
		$chains = $this->buildChains($roots, $this->maxLevel, new PropertyLoadContext(), $arSelect);
		return array_map(static fn(int $id) => $chains[$id], $normalized);
	}

	/** Добавляет CHAIN ко всем привязкам пакета свойств, индексированного по ID элементов. */
	public function attachChains(array &$properties, int $depth): void
	{
		$this->attachChainsWithContext($properties, $depth, new PropertyLoadContext());
	}

	protected function attachChainsWithContext(array &$properties, int $depth, PropertyLoadContext $context): void
	{
		$this->init($depth);
		$roots = [];
		foreach ($properties as $fields) {
			if (!$fields) {
				continue;
			}
			foreach (self::links($fields) as [, , $id]) {
				$roots[$id] = $id;
			}
		}
		$chains = $this->buildChains($roots, $depth, $context);
		foreach ($properties as &$fields) {
			if (!$fields) {
				continue;
			}
			foreach (self::links($fields) as [$code, $index, $id]) {
				self::setChain($fields, $code, $index, $chains[$id]);
			}
		}
	}

	private function buildChains(array $roots, int $depth, PropertyLoadContext $context, array $select = []): array
	{
		$this->preload($roots, $depth, $context, $select);
		$chains = [];
		foreach ($roots as $id) {
			$memo = [];
			$chains[$id] = $this->assemble($id, $id, $depth, $memo, $select);
		}
		return $chains;
	}

	private static function links(array $fields): \Generator
	{
		foreach ($fields as $code => $property) {
			$multiple = array_is_list($property);
			foreach ($multiple ? $property : [$property] as $index => $row) {
				if ($row['PROPERTY_TYPE'] === 'E') {
					yield [$code, $multiple ? $index : null, (int)$row['VALUE']];
				}
			}
		}
	}

	private static function setChain(array &$fields, $code, ?int $index, $chain): void
	{
		if ($index === null) {
			$fields[$code]['CHAIN'] = $chain;
		} else {
			$fields[$code][$index]['CHAIN'] = $chain;
		}
	}

	private function preload(array $ids, int $depth, PropertyLoadContext $context, array $select = []): void
	{
		$seen = [];
		while ($depth > 0 && $ids) {
			$key = serialize($select);
			$level = [];
			foreach ($ids as $id) {
				if ($id > 0 && !isset($seen[$id])) {
					$seen[$id] = true;
					$level[$id] = $id;
				}
			}
			$this->loadNodes($level, $key, $select, $context);
			if (--$depth === 0) {
				break;
			}
			$ids = [];
			foreach ($level as $id) {
				foreach (self::links($this->nodes[$key][$id]['PROPERTIES'] ?? []) as [, , $child]) {
					$ids[$child] = $child;
				}
			}
			if ($select && count($level) > 1) {
				// Корень другой цепочки как потомок нужен с базовым набором полей.
				$seen = [];
			}
			$select = [];
		}
	}

	private function loadNodes(array $level, string $key, array $select, PropertyLoadContext $context): void
	{
		$missing = array_diff_key($level, $this->nodes[$key] ?? []);
		foreach (array_chunk($missing, $context->batchSize) as $chunk) {
			$result = self::selectElementsByFilter(
				[], ['ID' => $chunk], false, false,
				array_merge($select, ['ID', 'IBLOCK_ID', 'DETAIL_PAGE_URL', 'NAME'])
			);
			$rows = [];
			while ($row = $result->GetNext()) {
				$rows[(int)$row['ID']] ??= $row;
			}
			foreach (self::loadPropertyBatch($rows, $context) as $row) {
				$this->nodes[$key][(int)$row['ID']] = $row;
			}
			foreach ($chunk as $id) {
				$this->nodes[$key][$id] ??= false;
			}
		}
	}

	/** Кеш готовых ветвей действует только для одного корня и учитывает остаток глубины. */
	private function assemble(int $id, int $root, int $remaining, array &$memo, array $select = []): array|false|null
	{
		if ($remaining <= 0 || $id === 0) {
			return null;
		}
		if (isset($memo[$remaining][$id])) {
			return $memo[$remaining][$id];
		}
		$item = $this->nodes[serialize($select)][$id] ?? false;
		if (!$item) {
			return false;
		}
		foreach (self::links($item['PROPERTIES']) as [$code, $index, $child]) {
			$chain = $child === $root ? null : $this->assemble($child, $root, $remaining - 1, $memo);
			self::setChain($item['PROPERTIES'], $code, $index, $chain);
		}
		return $memo[$remaining][$id] = $item;
	}

	/**
	 * Преобразование цепочки связанных элементов из массива в объекты абстрактного уровня
	 *
	 * @param array $arChain
	 *
	 * @return IblockElementItem
	 */
	public static function chainArrayToChainObject(array $arChain): IblockElementItem
	{
		return new IblockElementItem($arChain);
	}

	/**
	 * Выборка элементов инфоблока сразу в виде объектов Hipot\IbAbstractLayer\Types\IblockElementItem
	 *
	 * @param string[] $arOrder
	 * @param array    $arFilter
	 * @param false    $arGroupBy
	 * @param false    $arNavParams
	 * @param array    $arSelectFields
	 *
	 * @return array|mixed
	 */
	public static function getList(array $arOrder = ["SORT" => "ASC"], array $arFilter = [], $arGroupBy = false, $arNavParams = false, array $arSelectFields = [])
	{
		$arSelectFields[] = 'ID';
		$arSelectFields[] = 'IBLOCK_ID';

		$rsItems = \CIBlockElement::GetList($arOrder, $arFilter, $arGroupBy, $arNavParams, $arSelectFields);

		// fix select cnt by group by []
		if (!is_object($rsItems) || !method_exists($rsItems, 'GetNext')) {
			return $rsItems;
		}

		$depth = defined('ABSTRACT_LAYER_SELECT_CHAINS_DEPTH') ? ABSTRACT_LAYER_SELECT_CHAINS_DEPTH : self::DEFAULT_SELECT_LEVEL;
		$items = [];
		foreach (self::withElementProperties(self::iterateElementRows($rsItems), false, new self(), (int)$depth) as $row) {
			$items[] = new IblockElementItem($row);
		}

		return new Collection($items);
	}
}
