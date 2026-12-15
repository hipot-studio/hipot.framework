<?php
declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\ConnectionPool;
use Bitrix\Main\Context;
use Bitrix\Main\Data\LocalStorage\SessionLocalStorageManager;
use Bitrix\Main\Data\TaggedCache;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Request;
use Bitrix\Main\Result;
use Bitrix\Main\Session\ArraySession;
use Hipot\Model\EO_Utils;
use Hipot\Services\BitrixEngine;
use Hipot\Utils\UUtils;

require_once dirname(__DIR__, 2) . '/Stubs/EOUtilsBitrix.php';

final class EOUtilsRows
{
	public function __construct(private array $rows)
	{
	}

	public function fetch(): array|false
	{
		return array_shift($this->rows) ?? false;
	}
}

final class EOUtilsTable
{
	public static ?array $params = null;

	public static function getEntity(): object
	{
		return new stdClass();
	}

	public static function getTableName(): string
	{
		return 'items';
	}

	public static function getList(array $params): EOUtilsRows
	{
		self::$params = $params;
		return new EOUtilsRows([['ID' => 3], ['ID' => 4], ['ID' => 5]]);
	}
}

beforeEach(function () {
	BitrixEngine::resetInstance();
	EOUtilsTable::$params = null;
	$this->utils = UUtils::createObjectFromTrait(EO_Utils::class);
	$this->db = new class extends Connection {
		public array $calls = [];
		public string $fail = '';
		public string $sql = '';
		public array $rows = [['rank' => 4]];
		public ?Throwable $logged = null;

		public function writeToLog(Throwable $error): void
		{
			$this->logged = $error;
		}

		public function __call(string $method, array $args): void
		{
			$this->calls[] = $method;
			if ($method === $this->fail) {
				throw new RuntimeException($method);
			}
		}

		public function query(string $sql): EOUtilsRows
		{
			$this->sql = $sql;
			if ($this->fail === 'query') {
				throw new RuntimeException('query');
			}
			return new EOUtilsRows($this->rows);
		}
	};
	CurrentUser::set(new CurrentUser());
	Application::setConnection($this->db);
	Application::setInstance(new Application(
		new Context(new Request(), 's1'),
		new TaggedCache(),
		new ArraySession(),
		new SessionLocalStorageManager(),
		new ConnectionPool(),
		$this->db,
	));
});

afterEach(function () {
	BitrixEngine::resetInstance();
});

it('finishes a transaction exactly once', function ($value, bool $status, string $finish) {
	$result = $this->utils::wrapTransaction(static fn($arg) => $arg, $value);
	expect($result)->toBe($status)
		->and($this->db->calls)->toBe(['startTransaction', $finish]);
})->with([
	[true, true, 'commitTransaction'],
	[false, false, 'rollbackTransaction'],
	[new Result(), true, 'commitTransaction'],
	[new Result(false), false, 'rollbackTransaction'],
	[null, true, 'commitTransaction'],
	[0, false, 'commitTransaction'],
]);

it('does not retry a failed transaction operation', function (string $method, bool $value) {
	$this->db->fail = $method;
	expect(fn() => $this->utils::wrapTransaction(fn() => $value))->toThrow(RuntimeException::class, $method);
	expect($this->db->calls)->toBe($method === 'startTransaction' ? [$method] : ['startTransaction', $method]);
})->with([['startTransaction', true], ['commitTransaction', true], ['rollbackTransaction', false]]);

it('preserves the callback error even if rollback fails', function (string $fail) {
	$this->db->fail = $fail;
	$error = new TypeError('callback');
	expect(fn() => $this->utils::wrapTransaction(fn() => throw $error))->toThrow($error);
	expect($this->db->calls)->toBe(['startTransaction', 'rollbackTransaction'])
		->and($this->db->logged?->getMessage())->toBe($fail ?: null);
})->with(['', 'rollbackTransaction']);

it('uses the same ordering for rank and bounded neighbour lookup', function (array $order, string $field, string $direction) {
	$result = $this->utils::getNextPrevElementsById(4, $order, dm: EOUtilsTable::class);
	expect(preg_replace('~\s+~', ' ', $this->db->sql))->toContain("ORDER BY `items`.`{$field}` {$direction}")
		->and(EOUtilsTable::$params['order'])->toBe([$field => $direction])
		->and(EOUtilsTable::$params['offset'])->toBe(2)
		->and(EOUtilsTable::$params['limit'])->toBe(4)
		->and($result)->toBe(['PREV' => ['ID' => 3], 'NEXT' => ['ID' => 5]]);
})->with([[[], 'ID', 'ASC'], [['SORT' => 'DESC'], 'SORT', 'DESC']]);

it('skips the list query without a valid rank', function (array $rows, string $fail) {
	$this->db->rows = $rows;
	$this->db->fail = $fail;
	expect($this->utils::getNextPrevElementsById(4, dm: EOUtilsTable::class))
		->toBe(['PREV' => false, 'NEXT' => false])
		->and(EOUtilsTable::$params)->toBeNull()
		->and($this->db->logged?->getMessage())->toBe($fail ?: null);
})->with([[[], ''], [[['rank' => 0]], ''], [[], 'query']]);
