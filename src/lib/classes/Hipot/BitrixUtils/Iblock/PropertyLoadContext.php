<?php

declare(strict_types=1);

namespace Hipot\BitrixUtils\Iblock;

use Bitrix\Iblock\PropertyEnumerationTable;
use Bitrix\Iblock\PropertyTable;
use CIBlockProperty;

/** @internal Один экземпляр на генератор строк или отдельный обход графа. */
final class PropertyLoadContext
{
	private array $metadata = [];
	private array $enums = [];
	private array $loaded = [];

	public function __construct(public readonly int $batchSize = 100)
	{
		if ($batchSize < 1) {
			throw new \InvalidArgumentException('Размер пакета должен быть положительным');
		}
	}

	public function metadata(int $iblockId): array
	{
		if (isset($this->metadata[$iblockId])) {
			return $this->metadata[$iblockId];
		}
		// GetProperty возвращает BP.*. Пакетный API отдаёт только часть метаданных.
		$definitions = $groups = $lists = [];
		$result = CIBlockProperty::GetList(['SORT' => 'ASC', 'ID' => 'ASC'], ['IBLOCK_ID' => $iblockId]);
		while ($property = $result->Fetch()) {
			$definitions[$property['ID']] = $property;
			// Пользовательские типы оставляем ядру для ConvertFromDB.
			if ($property['PROPERTY_TYPE'] === PropertyTable::TYPE_LIST && empty($property['USER_TYPE'])) {
				$lists[$property['ID']] = $property['MULTIPLE'] === 'Y';
			} else {
				$groups[$property['ACTIVE']][] = $property['ID'];
			}
		}
		return $this->metadata[$iblockId] = [$definitions, $groups, $lists];
	}

	/** @param array<int, int> $enumIds Уникальные ID вариантов, индексированные по ID. */
	public function enums(array $enumIds): array
	{
		$missing = array_diff_key($enumIds, $this->loaded);
		foreach (array_chunk($missing, 1000) as $chunk) {
			$rows = PropertyEnumerationTable::query()
				->setSelect(['ID', 'PROPERTY_ID', 'VALUE', 'XML_ID', 'SORT'])
				->whereIn('ID', $chunk)
				->exec();
			while ($enum = $rows->fetch()) {
				$this->enums[$enum['PROPERTY_ID']][$enum['ID']] = $enum;
			}
		}
		// ID уникален в таблице. Запоминаем и отсутствующие варианты.
		$this->loaded += $missing;
		return $this->enums;
	}
}
