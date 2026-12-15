<?php
/**
 * hipot studio source file
 * User: <hipot AT ya DOT ru>
 * Date: 03.08.2019 23:30
 * @version pre 1.0
 */
namespace Hipot\Model;

use Bitrix\Main;
use Bitrix\Main\Data;
use Bitrix\Main\Application;
use Bitrix\Main\DB\SqlQueryException;
use Bitrix\Main\DB;
use Bitrix\Main\Entity\Query;
use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Objectify\EntityObject;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\ORM;
use Bitrix\Main\Result;
use Hipot\Services\BitrixEngine;
use Hipot\Utils\UUtils;
use Bitrix\Main\SystemException;
use stdClass;
use RuntimeException;

/**
 * Дополнительные утилиты для сущностей DataManager (для датамаппера)
 */
trait EO_Utils
{
	/**
	 * Get the value of a specific field with checks from a row when used fetch() instead of fetchObject()
	 *
	 * @param array  $row The row containing the fields.
	 * @param string $field The name of the field to retrieve.
	 *
	 * @return mixed The value of the field.
	 * @throws \RuntimeException if the specified field does not exist in the entity's table.
	 */
	public static function getRowField(array $row, string $field, ?Entity $entity = null)
	{
		if ($entity === null) {
			$entity = static::getEntity();
		}
		$entityFields = $entity->getFields();
		if (!isset($entityFields[$field])) {
			throw new \RuntimeException("Field '{$field}' does not exist in " . static::getTableName());
		}
		return $row[$field];
	}

	/**
	 * @param ScalarField $field
	 *
	 * @return DB\Result;
	 * @throws \Bitrix\Main\DB\SqlQueryException
	 */
	private static function addFieldDataTable(ScalarField $field): DB\Result
	{
		/** @var Data\Connection|DB\Connection $connection */
		$connection = self::getEntity()->getConnection();

		$query = 'ALTER   TABLE `' . self::getTableName() . '` ADD ' . $field->getName() . ' ';
		$query .= $connection->getSqlHelper()->getColumnTypeByField($field);
		$query .= $field->isRequired() ? ' NOT NULL' : '';
		return $connection->query($query);
	}

	/**
	 * Обновить поля сушьности после добавления его в getMap()
	 * удаленные из getMap удаляются из базы, а добавленные в него - добавляются
	 */
	public static function updateDataTable(): void
	{
		$entity = self::getEntity();
		/** @var Data\Connection|DB\Connection $connection */
		$connection = $entity->getConnection();

		$dbHasField = [];
		foreach ($connection->getTableFields(self::getTableName()) as $field) {
			if (!$entity->hasField($field->getName())) {
				$connection->dropColumn(
					self::getTableName(),
					$field->getName()
				);
			} else {
				$dbHasField[] = $field->getName();
			}
		}
		foreach ($entity->getFields() as $field) {
			/** @noinspection TypeUnsafeArraySearchInspection */
			if (!in_array($field->getName(), $dbHasField)) {
				self::addFieldDataTable($field);
			}
		}
	}

	/**
	 * Wraps provided callback with transaction
	 * @param callable $callback
	 * @param mixed ...$arguments
	 * @return bool Статус Result или bool. Остальные результаты не отменяют транзакцию.
	 * @throws SqlQueryException
	 * @throws \Throwable
	 */
	public static function wrapTransaction(callable $callback, ...$arguments): bool
	{
		$connection = BitrixEngine::getInstance()->connection;
		$connection->startTransaction();

		try {
			$result = $callback(...$arguments);
			$isSuccess = $result instanceof Result ? $result->isSuccess() : $result !== false;
		} catch (\Throwable $e) {
			try {
				$connection->rollbackTransaction();
			} catch (\Throwable $rollbackError) {
				UUtils::logException($rollbackError);
			}
			throw $e;
		}

		if (!$isSuccess) {
			$connection->rollbackTransaction();
			return false;
		}

		$connection->commitTransaction();
		return is_scalar($result) ? (bool)$result : true;
	}

	/**
	 * Deletes rows by filter.
	 * @param array $filter Filter does not look like filter in getList. It depends by current implementation.
	 * @return void
	 */
	public static function deleteBatch(array $filter)
	{
		$whereSql = Query::buildFilterSql(static::getEntity(), $filter);

		if ($whereSql != '') {
			$tableName = static::getTableName();
			$connection = Main\Application::getConnection();
			$connection->queryExecute("DELETE FROM {$tableName} WHERE {$whereSql}");
		}
	}

	/**
	 * Получить список колонок SQL-запросом, либо если уже был получен, то просто вернуть
	 * @param string $tableName имя таблицы
	 * @return array
	 */
	public static function getTableFields(string $tableName): array
	{
		$a = [];
		if (trim($tableName) != '' && Application::getConnection()->isTableExists($tableName)) {
			$fields = Application::getConnection()->getTableFields($tableName);
			foreach ($fields as $field) {
				$a[] = $field->getName();
			}
		}
		return $a;
	}

	/**
	 * @param int   $id
	 * @param array $order
	 * @param array $select
	 * @param array $filter
	 * @param class-string<\Bitrix\Main\ORM\Data\DataManager> $dm
	 *
	 * @return array{PREV:array|false, NEXT:array|false}
	 */
	public static function getNextPrevElementsById(int $id, array $order = [], array $select = ['ID'], array $filter = [], $dm = null): array
	{
		$dm = $dm ?? static::class;
		$order = $order ?: ['ID' => 'ASC'];

		// find start pos
		$connection = BitrixEngine::getInstance()->connection;
		$tableName = $dm::getTableName();
		$whereSql = Query::buildFilterSql($dm::getEntity(), $filter);
		if (empty($whereSql)) {
			$whereSql = ' 1 ';
		}
		$orderSql = '';
		foreach ($order as $orderF => $orderO) {
			$orderSql .= " `{$tableName}`.`{$orderF}` {$orderO}, ";
		}
		$orderSql = rtrim($orderSql, ', ');

		try {
			/** @noinspection SqlNoDataSourceInspection */
			$offset = $connection->query(
				"SELECT `ID`, `rank` FROM
						(SELECT 
							`{$tableName}`.`ID` AS `ID`,
								@rownum := @rownum + 1 AS `rank`
						FROM `{$tableName}` `{$tableName}`, (SELECT @rownum := 0) `r`
						WHERE {$whereSql}
						ORDER BY {$orderSql}
						) AS `list`
					WHERE `ID` = {$id}")->fetch();
		} catch (\Throwable $ignore) {
			UUtils::logException($ignore);
			$offset = false;
		}

		$rank = (int)($offset['rank'] ?? 0);
		if ($rank <= 0) {
			return ['PREV' => false, 'NEXT' => false];
		}

		$getListParams = [
			'order'  => $order,
			'select' => $select,
			'filter' => $filter,
			'limit'  => 4,
			'offset' => max($rank - 2, 0),
			'cache'  => ['ttl' => 3600 * 24 * 7, 'cache_joins' => true]
		];
		$list = $dm::getList($getListParams);

		$prev = $next = $iter = false;
		$bPrev = false;
		while ($row = $list->fetch()) {
			if ($bPrev) {
				$next = $row;
				break;
			}
			if ($row['ID'] == $id) {
				$prev = $iter;
				$bPrev = true;
			}
			$iter = $row;
		}
		return [
			'PREV' => $prev,
			'NEXT' => $next,
		];
	}

	/**
	 * Description: Retrieves statistic information based on the provided parameters.
	 *
	 * @param string $orderBy The field to order the results by.
	 * @param string $orderOrder The order of the results (ASC or DESC). Default is ASC.
	 * @param array  $filter An array of conditions to filter the results by.
	 * @param int    $cacheTtl The time-to-live (TTL) for caching the results. Default is 0 (no caching).
	 * @param class-string<\Bitrix\Main\ORM\Data\DataManager> $dm
	 *
	 * @return array An array containing the start result, end result, and total result.
	 */
	public static function getStatistic(string $orderBy, string $orderOrder = 'ASC', array $filter = [], int $cacheTtl = 0, $dm = null): array
	{
		$orderOrderRev = 'DESC';
		if (strtoupper($orderOrder) == 'DESC') {
			$orderOrderRev = 'ASC';
		}

		$dm = $dm ?? static::class;

		$resultStart = $dm::getList([
			'order' => [$orderBy => $orderOrder],
			'limit' => 1,
			'select' => ['ID'],
			'filter' => $filter,
			"cache" => ["ttl" => $cacheTtl, "cache_joins" => true]
		])->fetch();
		$resultEnd = $dm::getList([
			'order' => [$orderBy => $orderOrderRev],
			'limit' => 1,
			'select' => ['ID'],
			'filter' => $filter,
			'cache' => ['ttl' => $cacheTtl, "cache_joins" => true]
		])->fetch();
		$resultTotal = $dm::getList([
			'select' => ['CNT'],
			'runtime' => [
				new ORM\Fields\ExpressionField('CNT', 'COUNT(*)')
			],
			'filter' => $filter
		])->fetch();
		return [$resultStart, $resultEnd, $resultTotal];
	}

	/**
	 * Collects and transforms the values from an EntityObject into a standard object.
	 * If the EntityObject contains nested EntityObjects, it recursively processes them.
	 *
	 * @param EntityObject $object The source entity object whose values are to be collected and transformed.
	 *
	 * @return object An object containing the collected values from the EntityObject.
	 * @throws RuntimeException If a system exception occurs during value collection.
	 */
	public static function collectValuesFromEntityObject(EntityObject $object): object
	{
		try {
			$item = new stdClass();
			foreach ($object->collectValues() as $key => $value) {
				if ($value instanceof EntityObject) {
					$value = self::collectValuesFromEntityObject($value);
				}
				$item->{$key} = $value;
			}
			return $item;
		} catch (SystemException $e) {
			throw new RuntimeException($e->getMessage(), $e->getCode(), $e);
		}
	}
	
	/**
	 * Строит безопасное SQL-выражение WHERE из Bitrix-фильтра.
	 * Поддерживаемые префиксы: '>=', '<=', '>', '<', '=', '!=', '!', '@' (IN), '!@' (NOT IN), '%' (LIKE %v%), '!%' (NOT LIKE), '><' (BETWEEN).
	 */
	public static function buildWhereFromBitrixFilter(array $filter, \Bitrix\Main\DB\SqlHelper $sqlHelper): string
	{
		$conditions = [];
		$prefixes = ['><=', '><', '>=', '<=', '!=', '!@', '@', '!%', '%', '!', '>', '<', '='];
		
		foreach ($filter as $key => $value) {
			$op = '=';
			$field = (string)$key;
			
			foreach ($prefixes as $prefix) {
				if (str_starts_with($field, $prefix)) {
					$op = $prefix;
					$field = substr($field, strlen($prefix));
					break;
				}
			}
			
			$field = trim($field);
			if ($field === '') {
				continue;
			}
			
			$fieldSql = $sqlHelper->quote($field);
			
			switch ($op) {
				case '><':
				case '><=': // трактуем как BETWEEN (включительно)
					if (is_array($value) && count($value) === 2) {
						[$from, $to] = array_values($value);
						$from = $sqlHelper->forSql((string)$from);
						$to   = $sqlHelper->forSql((string)$to);
						$conditions[] = "{$fieldSql} BETWEEN '{$from}' AND '{$to}'";
					}
					break;
				
				case '@': // IN
					$list = is_array($value) ? $value : [$value];
					$list = array_map(static fn($value) => "'" . $sqlHelper->forSql((string)$value) . "'", $list);
					if (!empty($list)) {
						$conditions[] = "{$fieldSql} IN (" . implode(', ', $list) . ")";
					}
					break;
				
				case '!@': // NOT IN
					$list = is_array($value) ? $value : [$value];
					$list = array_map(static fn($value) => "'" . $sqlHelper->forSql((string)$value) . "'", $list);
					if (!empty($list)) {
						$conditions[] = "{$fieldSql} NOT IN (" . implode(', ', $list) . ")";
					}
					break;
				
				case '%': // LIKE %value%
					$val = $sqlHelper->forSql((string)$value);
					$conditions[] = "{$fieldSql} LIKE '%{$val}%'";
					break;
				
				case '!%': // NOT LIKE %value%
					$val = $sqlHelper->forSql((string)$value);
					$conditions[] = "{$fieldSql} NOT LIKE '%{$val}%'";
					break;
				
				case '!':
				case '!=':
					if ($value === null) {
						$conditions[] = "{$fieldSql} IS NOT NULL";
					} else {
						$val = $sqlHelper->forSql((string)$value);
						$conditions[] = "{$fieldSql} <> '{$val}'";
					}
					break;
				
				case '>=':
				case '<=':
				case '>':
				case '<':
				case '=':
				default:
					if ($value === null) {
						if ($op === '=') {
							$conditions[] = "{$fieldSql} IS NULL";
						}
					} else {
						$val = $sqlHelper->forSql((string)$value);
						$sqlOp = in_array($op, ['>=','<=','>','<','=','!='], true) ? $op : '=';
						$conditions[] = "{$fieldSql} {$sqlOp} '{$val}'";
					}
			}
		}
		
		return implode(' AND ', array_filter($conditions));
	}
}
