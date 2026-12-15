<?php

declare(strict_types=1);

use Bitrix\Main\Application;

final class ChainProbe
{
	public static function offers(int $count): array
	{
		$result = CIBlockElement::GetList(
			['ID' => 'ASC'],
			['IBLOCK_ID' => OFFERS_IBLOCK_ID, 'ACTIVE' => 'Y'],
			false, ['nTopCount' => $count], ['ID', 'IBLOCK_ID']
		);
		$rows = [];
		while ($row = $result->Fetch()) {
			$rows[(int)$row['ID']] = $row;
		}
		return $rows;
	}

	public static function links(array $ids): array
	{
		$links = [];
		foreach ($ids as $id) {
			$links[$id]['LINK'] = ['PROPERTY_TYPE' => 'E', 'VALUE' => $id];
		}
		return $links;
	}

	/** Включаем legacy-статистику, считаем только общий трекер. */
	public static function sql(callable $run): array
	{
		global $DB;
		$db = Application::getConnection();
		$previous = $DB->ShowSqlStat;
		$debug = $DB->arQueryDebug;
		$tracker = $db->startTracker(true);
		$DB->ShowSqlStat = true;
		try {
			$run();
		} finally {
			$db->stopTracker();
			$DB->ShowSqlStat = $previous;
			$DB->arQueryDebug = $debug;
		}
		$counts = ['total' => 0, 'fields' => 0, 'metadata' => 0, 'enum' => 0];
		foreach ($tracker->getQueries() as $query) {
			$sql = $query->getSql();
			$counts['total']++;
			$counts['fields'] += preg_match('/\bBE\.NAME\b/i', $sql);
			$counts['metadata'] += preg_match('/\bFROM\s+[\x60"]?b_iblock_property\b/i', $sql);
			$counts['enum'] += preg_match('/\bb_iblock_property_enum\b/i', $sql);
		}
		return $counts;
	}
}
