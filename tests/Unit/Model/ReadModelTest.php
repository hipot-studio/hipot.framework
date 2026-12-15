<?php
declare(strict_types=1);

use Bitrix\Highloadblock\HighloadBlockTable;
use Hipot\Model\DataManagerReadModel;
use Hipot\Model\HiBaseModel;

require_once dirname(__DIR__, 2) . '/Stubs/HiBlockBitrix.php';
require_once dirname(__DIR__, 2) . '/Stubs/ReadModelBitrix.php';
defined('B_PROLOG_INCLUDED') || define('B_PROLOG_INCLUDED', true);
require_once dirname(__DIR__, 3) . '/src/install/components/hipot/ajax/ajax.php';

class ReadFixtureTable
{
	public static array $queries = [];
	public static array $results = [];

	public static function getByPrimary(int $id, array $params): HiBlockOrmResult
	{
		$rows = [1 => ['ID' => 1, 'ACTIVE' => true], 2 => ['ID' => 2, 'ACTIVE' => false]];
		$row = $rows[$id] ?? null;
		return new HiBlockOrmResult($row && !array_diff_assoc($params['filter'], $row) ? [$row] : []);
	}

	public static function getList(array $params): HiBlockOrmResult
	{
		self::$queries[] = $params;
		return new HiBlockOrmResult(array_shift(self::$results));
	}
}

class ReadFixtureModel extends HiBaseModel
{
	public static function getDefaultFilter(): array
	{
		return ['ACTIVE' => true];
	}

	public static function toReadModel(array $row): array
	{
		return ['id' => $row['ID']];
	}
}

beforeEach(function () {
	$this->previousRows = HighloadBlockTable::$rows;
	$this->previousClass = HighloadBlockTable::$compiledDataClass;
	HighloadBlockTable::$rows = [['ID' => 1, 'NAME' => 'Items']];
	HighloadBlockTable::$compiledDataClass = ReadFixtureTable::class;
	ReadFixtureTable::$queries = [];
	ReadFixtureTable::$results = [];
	$this->controller = new HipotAjaxController();
});

afterEach(function () {
	HighloadBlockTable::$rows = $this->previousRows;
	HighloadBlockTable::$compiledDataClass = $this->previousClass;
});

it('preserves the projected entity and JSON string', function () {
	$build = $this->controller->getAutoWiredParameters()[0]->constructor;
	$entity = $build(DataManagerReadModel::class, 'Items', '1');
	expect(DataManagerReadModel::buildById(ReadFixtureTable::class, 1)->getEntityObject())->toBe(['id' => 1])
		->and($this->controller->getEntityAction($entity))->toBe('{"id":1}')
		->and($this->controller->getErrors())->toBe([]);
});

it('reports missing and filtered rows before projection', function (int $id) {
	expect(DataManagerReadModel::findById(ReadFixtureTable::class, $id))->toBeNull();
	expect(fn() => DataManagerReadModel::buildById(ReadFixtureTable::class, $id))->toThrow(OutOfBoundsException::class);
	$build = $this->controller->getAutoWiredParameters()[0]->constructor;
	$entity = $build(DataManagerReadModel::class, 'Items', $id);
	expect($entity->getEntityObject())->toBe([])
		->and($this->controller->getErrors()[0]->getCode())->toBe('ENTITY_NOT_FOUND');
})->with([2, 99]);

it('reports zero rows without stale or missing boundary IDs', function (array $boundary) {
	ReadFixtureTable::$results = [$boundary, $boundary, [['CNT' => '0']]];
	$json = $this->controller->getEntityStatAction('Items', []);
	expect(json_decode($json, true))->toBe(['START_ID' => null, 'END_ID' => null, 'TOTAL_ROWS' => 0])
		->and(ReadFixtureTable::$queries[0]['order'])->toBe(['ID' => 'ASC'])
		->and(ReadFixtureTable::$queries[1]['order'])->toBe(['ID' => 'DESC']);
})->with([[[]], [[['ID' => 7]]]]);

it('preserves count types, first sort pair and mandatory filters', function () {
	ReadFixtureTable::$results = [[['ID' => '8']], [['ID' => '2']], [['CNT' => '3']]];
	$json = $this->controller->getEntityStatAction('Items', ['SORT' => 'DESC', 'ID' => 'ASC'], ['ACTIVE' => false]);
	expect(json_decode($json, true))->toBe(['START_ID' => '8', 'END_ID' => '2', 'TOTAL_ROWS' => '3'])
		->and(ReadFixtureTable::$queries[0]['order'])->toBe(['SORT' => 'DESC'])
		->and(ReadFixtureTable::$queries[2]['filter'])->toBe(['ACTIVE' => true]);
});

it('rejects malformed sorting before querying statistics', function (array $order) {
	$this->controller->getEntityStatAction('Items', $order);
	expect($this->controller->getErrors()[0]->getCode())->toBe('INVALID_ENTITY_ORDER')
		->and(ReadFixtureTable::$queries)->toBe([]);
})->with([[['ID' => []]], [['ID' => 'wrong']], [['ASC']]]);

it('reports an unknown block without compiling a missing row', function () {
	$this->controller->getEntityStatAction('Missing', []);
	expect($this->controller->getErrors()[0]->getCode())->toBe('ENTITY_TYPE_NOT_FOUND');
});
