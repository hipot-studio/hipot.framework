<?php

declare(strict_types=1);

use Bitrix\Main\Data\TaggedCache;
use Hipot\BitrixUtils\PhpCacher;
use Hipot\BitrixUtils\PhpCacherOptions;
use Hipot\Services\BitrixEngine;

it('retries an aborted calculation and reads the next successful write', function (bool $throws): void {
	$tag = 'hipot_tests/phpcacher/' . bin2hex(random_bytes(12));
	$level = ob_get_level();

	try {
		if ($throws) {
			$error = new RuntimeException('calculation failed');
			expect(fn() => PhpCacher::cache($tag, 60, static fn() => throw $error))->toThrow($error);
		} else {
			expect(PhpCacher::cache($tag, 60, static fn() => null))->toBeFalse()
				->and(PhpCacher::$LAST_ERROR)->toBe('NO DATA PUSH TO CACHE...');
		}

		expect(ob_get_level())->toBe($level)
			->and(PhpCacher::cache($tag, 60, static fn() => ['id' => 7]))->toBe(['id' => 7])
			->and(PhpCacher::cache($tag, 60, static fn() => throw new LogicException('Expected a hit')))->toBe(['id' => 7])
			->and(ob_get_level())->toBe($level);
	} finally {
		PhpCacher::clearDirByTag($tag);
	}
})->with([true, false]);

it('invalidates only the tagged outer directory and preserves the untagged inner hit', function (): void {
	$engine = BitrixEngine::getInstance();
	$previous = $engine->taggedCache;
	$tags = new TaggedCache();
	$tag = 'hipot_test_' . bin2hex(random_bytes(12));
	$outer = 'hipot_tests/phpcacher/' . $tag . '_outer';
	$inner = 'hipot_tests/phpcacher/' . $tag . '_inner';
	$engine->taggedCache = $tags;
	try {
		$read = static function () use ($tag, $inner) {
			return PhpCacher::cacheWithOptions($inner, 60, static function (array $params) use ($tag) {
				$params['cacher']->get()->registerTag($tag);
				return 7;
			}, new PhpCacherOptions(taggedCache: false));
		};
		$value = PhpCacher::cacheWithOptions($outer, 60, static function (array $params) use ($read, $tag) {
			$value = $read();
			$params['cacher']->get()->registerTag($tag);
			return $value;
		}, new PhpCacherOptions(taggedCache: true));

		expect($value)->toBe(7)
			->and(PhpCacher::cache($outer, 60, static fn() => 8))->toBe(7);
		$tags->clearByTag($tag);
		expect(PhpCacher::cache($outer, 60, static fn() => 8))->toBe(8)
			->and(PhpCacher::cache($inner, 60, static fn() => 9))->toBe(7);
	} finally {
		$engine->taggedCache = $previous;
		$tags->clearByTag($tag);
		PhpCacher::clearDirByTag($outer);
		PhpCacher::clearDirByTag($inner);
	}
});

it('persists false across both APIs and reads it as native Bitrix data', function (): void {
	$tag = 'hipot_tests/phpcacher/' . bin2hex(random_bytes(12));
	$options = new PhpCacherOptions(taggedCache: false, cacheServiceName: '');
	$miss = static fn() => throw new LogicException('Expected cached false');
	try {
		expect(PhpCacher::cacheWithOptions($tag, 60, static fn() => false, $options))->toBeFalse()
			->and(PhpCacher::$LAST_ERROR)->toBe('')
			->and(PhpCacher::cacheWithOptions($tag, 60, $miss, $options))->toBeFalse();

		$cache = clone BitrixEngine::getInstance()->cache;
		$key = 'cacher_' . md5(serialize([]) . $tag);
		expect($cache->initCache(60, $key, '/php/' . $tag))->toBeTrue()
			->and($cache->getVars())->toBeFalse();
		if (!defined('PHPCACHER_DEFAULT_CACHE_SERVICE') || empty(PHPCACHER_DEFAULT_CACHE_SERVICE)) {
			expect(PhpCacher::cache($tag, 60, $miss))->toBeFalse();
		}
	} finally {
		PhpCacher::clearDirByTagWithOptions($tag, $options);
	}
});

it('clears all parameter variants on the selected engine only', function (): void {
	$engine = BitrixEngine::getInstance();
	$previous = $engine->serviceLocator;
	$locator = (new ReflectionClass($previous))->newInstanceWithoutConstructor();
	$memory = new class implements \Bitrix\Main\Data\CacheEngineInterface {
		private array $data = [];

		public function isAvailable(): bool
		{
			return true;
		}

		public function isCacheExpired($path): bool
		{
			return false;
		}

		public function clean($baseDir, $initDir = false, $filename = false): void
		{
			if ($filename !== false) {
				unset($this->data[$initDir][$filename]);
				return;
			}
			unset($this->data[$initDir]);
		}

		public function read(&$vars, $baseDir, $initDir, $filename, $ttl): bool
		{
			if (!isset($this->data[$initDir][$filename])) {
				return false;
			}
			$vars = $this->data[$initDir][$filename];
			return true;
		}

		public function write($vars, $baseDir, $initDir, $filename, $ttl): void
		{
			$this->data[$initDir][$filename] = $vars;
		}
	};
	$locator->addInstance('test.memory', $memory);
	$a = new PhpCacherOptions(taggedCache: false, cacheServiceName: 'test.memory');
	$b = new PhpCacherOptions(taggedCache: false, cacheServiceName: '');
	$tag = 'hipot_tests/phpcacher/' . bin2hex(random_bytes(12));
	$load = static fn($options, $id, $value) => PhpCacher::cacheWithOptions(
		$tag, 60, static fn() => $value, $options, ['id' => $id]
	);
	$engine->serviceLocator = $locator;
	try {
		expect($load($a, 1, false))->toBeFalse()
			->and($load($a, 1, 99))->toBeFalse()
			->and($load($a, 2, 2))->toBe(2)
			->and($load($b, 1, 3))->toBe(3);
		PhpCacher::clearEntry($tag, ['id' => 1], $a);
		expect($load($a, 1, 7))->toBe(7)
			->and($load($a, 2, 8))->toBe(2)
			->and($load($b, 1, 9))->toBe(3);
		PhpCacher::clearDirByTagWithOptions($tag, $a);
		expect($load($a, 1, 4))->toBe(4)
			->and($load($a, 2, 5))->toBe(5)
			->and($load($b, 1, 6))->toBe(3);
	} finally {
		$engine->serviceLocator = $previous;
		PhpCacher::clearDirByTagWithOptions($tag, $b);
	}
});
