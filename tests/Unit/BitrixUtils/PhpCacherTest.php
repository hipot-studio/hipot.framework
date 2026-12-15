<?php

declare(strict_types=1);

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Data\Cache;
use Bitrix\Main\Data\TaggedCache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Request;
use Hipot\BitrixUtils\HiBlockApps;
use Hipot\BitrixUtils\PhpCacher;
use Hipot\BitrixUtils\PhpCacherOptions;
use Hipot\Services\BitrixEngine;
use Tests\Support\BitrixEngineTestContext;

require_once dirname(__DIR__, 2) . '/Stubs/HiBlockBitrix.php';

beforeEach(function (): void {
	$this->context = BitrixEngineTestContext::install();
	$engine = $this->context->engine;
	$engine->request = new class extends Request {
		public function get(string $name): mixed
		{
			return $this[$name] ?? null;
		}
	};
	$engine->serviceLocator = new ServiceLocator();
	// The cloned data cache and shared tagged cache report to the same log.
	$this->log = new class extends ArrayObject {
		public array $failures = [];

		public function appendEvent(string $event, mixed $value = null): void
		{
			$this[] = $event === 'endData' ? [$event, $value] : $event;
			if (isset($this->failures[$event])) {
				throw $this->failures[$event];
			}
		}
	};
	$engine->cache = new class($this->log) extends Cache {
		public bool $hit = false;
		public array $key = [];

		public function __construct(private ArrayObject $log) {}

		public function noOutput(): void
		{
			$this->log[] = 'noOutput';
		}

		public function cleanDir($dir): void
		{
			$this->log[] = ['cleanDir', $dir];
		}

		public function clean($id, $dir): void
		{
			$this->log[] = ['clean', $id, $dir];
		}

		public function startDataCache($ttl, $id, $dir, $vars = []): bool
		{
			expect($vars)->toBeFalse();
			$this->log[] = 'startData';
			$this->key = [$ttl, $id, $dir];
			return !$this->hit;
		}

		public function getVars(): array
		{
			$this->log[] = 'getVars';
			return $this->key;
		}

		public function endDataCache($data): void
		{
			$this->log->appendEvent('endData', $data);
		}

		public function abortDataCache(): void
		{
			$this->log->appendEvent('abortData');
		}
	};
	$engine->taggedCache = new class($this->log) extends TaggedCache {
		public function __construct(private ArrayObject $log) {}

		public function startTagCache($dir): void
		{
			$this->log->appendEvent('startTag');
		}

		public function registerTag(string $tag): void
		{
			$this->log[] = ['tag', $tag];
		}

		public function endTagCache(): void
		{
			$this->log->appendEvent('endTag');
		}

		public function abortTagCache(): void
		{
			$this->log->appendEvent('abortTag');
		}
	};
});

afterEach(function (): void {
	$this->context->restore();
	PhpCacher::$LAST_ERROR = '';
});

it('rejects invalid arguments before accessing the cache', function ($tag, $ttl, $error): void {
	expect(PhpCacher::cache($tag, $ttl, static fn() => throw new LogicException()))->toBeFalse()
		->and(PhpCacher::$LAST_ERROR)->toBe($error)
		->and((array)$this->log)->toBe([]);
})->with([
	['  ', 10, 'BAD TAG NAME ARGUMENT...'],
	['items', -1, 'BAD CACHE TIME ARGUMENT...'],
]);

it('reads the existing key without executing the callback or opening tags', function (): void {
	BitrixEngine::getInstance()->cache->hit = true;
	$result = PhpCacher::cache(
		tagName: ' items ',
		cacheTime: 60,
		callbackFunction: static fn() => throw new LogicException(),
		params: ['id' => 7],
	);
	expect($result)->toBe([60, 'cacher_e52e93010377ee83786f78d456f98440', '/php/items'])
		->and((array)$this->log)->toBe(['noOutput', 'startData', 'getVars']);
});

it('passes parameters and a weak reference through the legacy entry point', function (): void {
	$result = PhpCacher::returnCacheDataAndSave('items', 60, static function (array $params) {
		expect($params['cacher'])->toBeInstanceOf(WeakReference::class)
			->and($params['cacher']->get())->toBeInstanceOf(PhpCacher::class);
		return $params['id'];
	}, ['id' => 7]);

	expect($result)->toBe(7)
		->and((array)$this->log)->toBe(['noOutput', 'startData', 'startTag', 'endTag', ['endData', 7]]);
});

it('passes non-null results unchanged to Bitrix on a miss', function (): void {
	foreach ([false, true, 0, 0.0, '', '0', [], ['id' => 7], new stdClass()] as $value) {
		$this->log->exchangeArray([]);
		expect(PhpCacher::cache('items', 60, static fn() => $value))->toBe($value)
			->and($this->log[4])->toBe(['endData', $value])
			->and(PhpCacher::$LAST_ERROR)->toBe('');
	}
});

it('reports null and resets the error on the next call with zero TTL', function (): void {
	expect(PhpCacher::cache('items', 60, static fn() => null))->toBeFalse()
		->and(PhpCacher::$LAST_ERROR)->toBe('NO DATA PUSH TO CACHE...')
		->and(PhpCacher::cache('items', 0, static fn() => 7))->toBe(7)
		->and(PhpCacher::$LAST_ERROR)->toBe('');
});

it('aborts tags before data for null', function (): void {
	PhpCacher::cache('items', 60, static fn() => null);
	expect((array)$this->log)->toBe(['noOutput', 'startData', 'startTag', 'abortTag', 'abortData']);
});

it('keeps the outer cache usable after an inner error', function (): void {
	$result = PhpCacher::cache('outer', 60, static function () {
		$error = new TypeError('inner');
		try {
			PhpCacher::cache('inner', 60, static fn() => throw $error);
		} catch (TypeError $caught) {
			expect($caught)->toBe($error);
			return 7;
		}
		throw new LogicException('Expected callback error');
	});

	expect($result)->toBe(7)
		->and((array)$this->log)->toBe([
			'noOutput', 'startData', 'startTag',
			'noOutput', 'startData', 'startTag', 'abortTag', 'abortData',
			'endTag', ['endData', 7],
		]);
});

it('preserves the callback exception even if cleanup fails', function (): void {
	$error = new RuntimeException('callback');
	$this->log->failures['abortTag'] = new Error('tags');
	$this->log->failures['abortData'] = new Error('data');
	expect(fn() => PhpCacher::cache('items', 60, static fn() => throw $error))->toThrow($error);
	expect((array)$this->log)->toBe(['noOutput', 'startData', 'startTag', 'abortTag', 'abortData']);
});

it('aborts data without popping another tag scope when Bitrix fails', function ($event, $expected): void {
	$error = new RuntimeException($event);
	$this->log->failures[$event] = $error;
	expect(fn() => PhpCacher::cache('items', 60, static fn() => $event === 'abortTag' ? null : 7))->toThrow($error);
	expect((array)$this->log)->toBe($expected);
})->with([
	['startTag', ['noOutput', 'startData', 'startTag', 'abortData']],
	['endTag', ['noOutput', 'startData', 'startTag', 'endTag', 'abortData']],
	['abortTag', ['noOutput', 'startData', 'startTag', 'abortTag', 'abortData']],
]);

it('propagates a write error without closing a completed scope twice', function (): void {
	$error = new RuntimeException('write failed');
	$this->log->failures['endData'] = $error;
	expect(fn() => PhpCacher::cache('items', 60, static fn() => 7))->toThrow($error);
	expect((array)$this->log)->toBe(['noOutput', 'startData', 'startTag', 'endTag', ['endData', 7]]);
});

it('shares the legacy key and skips tagging on hits', function (): void {
	BitrixEngine::getInstance()->cache->hit = true;
	$result = PhpCacher::cacheWithOptions(
		tagName: 'items',
		cacheTime: 60,
		callbackFunction: static fn() => throw new LogicException(),
		options: new PhpCacherOptions(taggedCache: true),
		params: ['id' => 7],
	);
	expect($result)->toBe([60, 'cacher_e52e93010377ee83786f78d456f98440', '/php/items'])
		->and((array)$this->log)->toBe(['noOutput', 'startData', 'getVars']);
});

it('registers tags only during an enabled callback', function (?bool $enabled): void {
	$saved = null;
	$result = PhpCacher::cacheWithOptions('items', 60, static function (array $params) use (&$saved) {
		$saved = $params['cacher']->get();
		$saved->registerTag('first');
		$saved->registerTag('second');
		return $params['id'];
	}, new PhpCacherOptions(taggedCache: $enabled), ['id' => 7]);
	$saved->registerTag('late');

	expect($result)->toBe(7)
		->and((array)$this->log)->toBe($enabled === false
			? ['noOutput', 'startData', ['endData', 7]]
			: ['noOutput', 'startData', 'startTag', ['tag', 'first'], ['tag', 'second'], 'endTag', ['endData', 7]]);
})->with([[null], [true], [false]]);

it('keeps the outer tag context and isolates an inner null result', function (): void {
	$result = PhpCacher::cache('outer', 60, static function (array $params) {
		$inner = PhpCacher::cacheWithOptions('inner', 60, static function (array $innerParams) {
			$innerParams['cacher']->get()->registerTag('ignored');
			return null;
		}, new PhpCacherOptions(taggedCache: false));
		expect($inner)->toBeFalse()->and(PhpCacher::$LAST_ERROR)->toBe('NO DATA PUSH TO CACHE...');
		$params['cacher']->get()->registerTag('outer');
		return 7;
	});

	expect($result)->toBe(7)
		->and(PhpCacher::$LAST_ERROR)->toBe('')
		->and((array)$this->log)->toBe([
			'noOutput', 'startData', 'startTag',
			'noOutput', 'startData', 'abortData',
			['tag', 'outer'], 'endTag', ['endData', 7],
		]);
});

it('does not propagate disabled tagging to a nested legacy call', function (): void {
	PhpCacher::cacheWithOptions('outer', 60, static function () {
		return PhpCacher::cache('inner', 60, static fn() => 7);
	}, new PhpCacherOptions(taggedCache: false));
	expect((array)$this->log)->toBe([
		'noOutput', 'startData',
		'noOutput', 'startData', 'startTag', 'endTag', ['endData', 7],
		['endData', 7],
	]);
});

it('publishes the error of each completed level', function (): void {
	PhpCacher::cache('outer', 60, static function () {
		PhpCacher::cache('middle', 60, static function () {
			PhpCacher::cache('', 60, static fn() => 1);
			expect(PhpCacher::$LAST_ERROR)->toBe('BAD TAG NAME ARGUMENT...');
			return null;
		});
		expect(PhpCacher::$LAST_ERROR)->toBe('NO DATA PUSH TO CACHE...');
		return false;
	});
	expect(PhpCacher::$LAST_ERROR)->toBe('');
});

it('clears nested errors on exception without aborting disabled tags', function (): void {
	$error = new RuntimeException('outer');
	$callback = static function () use ($error) {
		PhpCacher::cache('inner', -1, static fn() => 1);
		expect(PhpCacher::$LAST_ERROR)->toBe('BAD CACHE TIME ARGUMENT...');
		throw $error;
	};
	expect(fn() => PhpCacher::cacheWithOptions('outer', 60, $callback, new PhpCacherOptions(false)))->toThrow($error);
	expect(PhpCacher::$LAST_ERROR)->toBe('')
		->and((array)$this->log)->toBe(['noOutput', 'startData', 'abortData']);
});

it('resolves the explicit cache service through BitrixEngine', function (): void {
	$locator = new class extends ServiceLocator {
		public array $names = [];

		public function has(string $name): bool
		{
			$this->names[] = $name;
			return false;
		}
	};
	BitrixEngine::getInstance()->serviceLocator = $locator;
	foreach (['cache.example', '', null] as $service) {
		PhpCacher::cacheWithOptions('items', 60, static fn() => 1, new PhpCacherOptions(cacheServiceName: $service));
	}
	PhpCacher::clearDirByTagWithOptions(' items ', new PhpCacherOptions(cacheServiceName: 'cache.example'));
	PhpCacher::clearDirByTag('items');
	expect($locator->names)->toBe(['cache.example', '', '', 'cache.example', ''])
		->and(array_slice((array)$this->log, -2))->toBe([['cleanDir', '/php/items'], ['cleanDir', '/php/items']]);
});

it('never clears the cache root for a blank directory name', function (): void {
	PhpCacher::clearEntry(' ');
	PhpCacher::clearDirByTag('  ');
	PhpCacher::clearDirByTagWithOptions('', new PhpCacherOptions(cacheServiceName: 'cache.example'));
	expect((array)$this->log)->toBe([]);
});

it('clears exactly the cache key used for a single registry', function (): void {
	$params = ['hiBlockName' => 'Settings'];
	BitrixEngine::getInstance()->cache->hit = true;
	[, $id, $directory] = PhpCacher::cache('items', 60, static fn() => [], params: $params);
	PhpCacher::clearEntry(' items ', $params);
	expect((array)$this->log)->toBe(['noOutput', 'startData', 'getVars', ['clean', $id, $directory]]);
});

it('rejects blank settings names before opening the cache', function (string $name): void {
	expect(HiBlockApps::getCustomSettingsList($name))->toBeFalse()
		->and((array)$this->log)->toBe([]);
})->with(['', " \t "]);

it('aborts missing settings and retries after the block becomes available', function (): void {
	$rows = HighloadBlockTable::$rows;
	$class = HighloadBlockTable::$compiledDataClass;
	$query = HighloadBlockTable::$lastListQuery;
	try {
		HighloadBlockTable::$rows = [];
		expect(HiBlockApps::getCustomSettingsList('Settings'))->toBeFalse()
			->and((array)$this->log)->toBe(['noOutput', 'startData', 'startTag', 'abortTag', 'abortData']);

		HighloadBlockTable::$rows = [['ID' => 7, 'NAME' => 'Settings']];
		$manager = new class {
			public static function getList(array $params): HiBlockOrmResult
			{
				return new HiBlockOrmResult([['UF_CODE' => 'count', 'UF_VALUE' => '0']]);
			}
		};
		HighloadBlockTable::$compiledDataClass = $manager::class;
		expect(HiBlockApps::getCustomSettingsList(' Settings '))->toBe(['count' => '0'])
			->and($this->log[9])->toBe(['endData', ['count' => '0']]);
	} finally {
		HighloadBlockTable::$rows = $rows;
		HighloadBlockTable::$compiledDataClass = $class;
		HighloadBlockTable::$lastListQuery = $query;
	}
});

// Формирование ключа происходит после создания PhpCacher и до проверки clear_cache.
final class PhpCacherRefreshOnSerialize
{
	public function __serialize(): array
	{
		BitrixEngine::getInstance()->refreshContext();
		return [];
	}
}

it('checks clear_cache against the request and user refreshed during key generation', function (bool $admin): void {
	$engine = BitrixEngine::getInstance();
	$request = new class extends Request {
		public function get(string $name): mixed
		{
			return $name === 'clear_cache' ? 'Y' : null;
		}
	};
	$engine->app = new \Bitrix\Main\Application(
		new \Bitrix\Main\Context($request, 's1'),
		$engine->taggedCache,
		new \Bitrix\Main\Session\ArraySession(),
		new \Bitrix\Main\Data\LocalStorage\SessionLocalStorageManager(),
		new \Bitrix\Main\ConnectionPool(),
	);
	$previous = array_intersect_key($GLOBALS, ['USER' => true]);
	try {
		$GLOBALS['USER'] = new CUser(7, $admin);
		PhpCacher::cache('items', 60, static fn() => 7, params: [new PhpCacherRefreshOnSerialize()]);
		expect(in_array(['cleanDir', '/php/items'], (array)$this->log, true))->toBe($admin);
	} finally {
		unset($GLOBALS['USER']);
		if (array_key_exists('USER', $previous)) {
			$GLOBALS['USER'] = $previous['USER'];
		}
	}
})->with([true, false]);

it('can calculate cached data without an HTTP request', function (): void {
	BitrixEngine::getInstance()->request = null;
	expect(PhpCacher::cache('items', 60, static fn() => 7))->toBe(7)
		->and($this->log[0])->toBe('noOutput');
});
