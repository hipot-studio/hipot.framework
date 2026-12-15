<?php

declare(strict_types=1);

use Bitrix\Main\Data\Cache;
use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Request;
use Hipot\BitrixUtils\PhpCacher;
use Hipot\BitrixUtils\PhpCacherOptions;
use Hipot\Services\BitrixEngine;
use Tests\Support\BitrixEngineTestContext;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

// Pest не задаёт путь к автозагрузчику для дочернего процесса PHPUnit.
if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
	define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__, 3) . '/vendor/autoload.php');
}

final class PhpCacherServiceTest extends TestCase
{
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testGlobalServiceAndExplicitOverridesForBothOperations(): void
	{
		define('PHPCACHER_DEFAULT_CACHE_SERVICE', 'cache.global');
		$locator = new class extends ServiceLocator {
			public array $names = [];

			public function has(string $name): bool
			{
				$this->names[] = $name;
				return false;
			}
		};
		$request = new class extends Request {
			public function get(string $name): mixed
			{
				return null;
			}
		};
		$cache = new class extends Cache {
			public function noOutput(): void {}
			public function startDataCache(): bool { return false; }
			public function getVars(): int { return 7; }
			public function cleanDir(string $dir): void {}
		};
		$engine = new BitrixEngine(request: $request, cache: $cache, serviceLocator: $locator);
		BitrixEngineTestContext::run($engine, static function (): void {
			$callback = static fn() => throw new LogicException('Expected a hit');
			PhpCacher::cache('items', 60, $callback, 'cache.legacy');
			PhpCacher::clearDirByTag('items');
			foreach ([null, 'cache.custom', ''] as $service) {
				$options = new PhpCacherOptions(cacheServiceName: $service);
				PhpCacher::cacheWithOptions('items', 60, $callback, $options);
				PhpCacher::clearDirByTagWithOptions('items', $options);
			}
		});
		self::assertSame([
			'cache.global', 'cache.global',
			'cache.global', 'cache.global',
			'cache.custom', 'cache.custom',
			'', '',
		], $locator->names);
	}
}
