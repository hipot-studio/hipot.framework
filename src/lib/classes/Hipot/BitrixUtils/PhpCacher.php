<?php
namespace Hipot\BitrixUtils;

use Hipot\Services\BitrixEngine;
use Bitrix\Main\Data\CacheEngineInterface;
use Bitrix\Main\Data\Cache;

/**
 * Класс для работы с кешированием (как обертка над логикой в виде анонимной функции, возвращающей данные)
 * @version 4.0
 */
final class PhpCacher
{
	/**
	 * @var \Bitrix\Main\Data\Cache
	 */
	private $cache;
	/**
	 * @var \Bitrix\Main\Data\TaggedCache
	 */
	private $taggedCache;
	private bool $tagCacheStarted = false;

	/**
	 * Последняя ошибка при попытке записи в кеш
	 * @var string
	 */
	public static string $LAST_ERROR = '';

	public function __construct(private readonly BitrixEngine $engine, ?CacheEngineInterface $cacheEngine = null)
	{
		if ($cacheEngine === null) {
			$this->cache = clone $engine->cache;
		} else {
			$this->cache = new Cache($cacheEngine);
		}
		$this->taggedCache = $engine->taggedCache;
	}

	public static function getInstance(string $cacheServiceName = ''): self
	{
		$engine = BitrixEngine::getInstance();
		return new self($engine, $engine->getService($cacheServiceName));
	}

	/**
	 * Записываем и возвращает данные в кэш по пути /bitrix/cache/php/$tagName/ с возможностью указать в функции $callbackFunction теги для кэша.
	 *
	 * В случае ошибки в статичной переменной $LAST_ERROR - будет строка с ошибкой
	 *
	 * @param string                   $tagName  тег хранения по пути /bitrix/cache/php/$tagName/
	 * @param int                      $cacheTime время кеша
	 * @param callable                 $callbackFunction в анонимной функции можно регистрировать и теги для управляемого кеша:
	 * <code>
	 *     BitrixEngine::getInstance()->taggedCache->registerTag("iblock_id_43");  // @see CIBlock::registerWithTagCache($catalog_id);
	 *     BitrixEngine::getInstance()->taggedCache->registerTag("iblock_id_new");
	 *
	 *     // Для отключения тегирования одного вызова используйте cacheWithOptions()
	 *     // с new PhpCacherOptions(taggedCache: false).</code>
	 * @param string $cacheServiceName '' Использовать DI для службы кэширования (настроить в .settings_extra.php службу 'cache.apc'). Глобально задается
	 * константой <code>PHPCACHER_DEFAULT_CACHE_SERVICE = 'cache.apc'</code>)
	 *
	 * @param array $params массив параметров функции (передаются в <code>$callbackFunction({'cacher':\WeakReference})</code> а также влияют на идентификатор кеша $cacheId)
	 *
	 * @return false|array|mixed
	 */
	public static function cache(string $tagName, int $cacheTime, callable $callbackFunction, string $cacheServiceName = '', array $params = [])
	{
		return self::runCache($tagName, $cacheTime, $callbackFunction, $params, $cacheServiceName, null);
	}

	/** Настройки действуют только на этот вызов и не входят в ключ кеша. */
	public static function cacheWithOptions(
		string $tagName,
		int $cacheTime,
		callable $callbackFunction,
		PhpCacherOptions $options,
		array $params = [],
	): mixed
	{
		return self::runCache($tagName, $cacheTime, $callbackFunction, $params, '', $options);
	}

	/** Регистрирует тег только в активном контексте этого экземпляра. */
	public function registerTag(string $tag): void
	{
		if ($this->tagCacheStarted) {
			$this->taggedCache->registerTag($tag);
		}
	}

	private static function runCache(
		string $tagName,
		int $cacheTime,
		callable $callbackFunction,
		array $params,
		string $cacheServiceName,
		?PhpCacherOptions $options,
	): mixed
	{
		$lastError = '';
		self::$LAST_ERROR = '';
		try {
			$cacher = self::getInstance(self::resolveCacheServiceName($options, $cacheServiceName));
			return $cacher->cacheInternal($tagName, $cacheTime, $callbackFunction, $params, $options?->taggedCache, $lastError);
		} finally {
			// Внутренняя ошибка доступна вызывающему коду до завершения внешнего вызова.
			self::$LAST_ERROR = $lastError;
		}
	}

	private static function resolveCacheServiceName(?PhpCacherOptions $options, string $legacyName = ''): string
	{
		if ($options?->cacheServiceName !== null) {
			return $options->cacheServiceName;
		}
		if (defined('PHPCACHER_DEFAULT_CACHE_SERVICE') && !empty(PHPCACHER_DEFAULT_CACHE_SERVICE)) {
			return PHPCACHER_DEFAULT_CACHE_SERVICE;
		}
		return $legacyName;
	}

	private function cacheInternal(
		string $tagName,
		int $cacheTime,
		callable $callbackFunction,
		array $params,
		?bool $taggedCache,
		string &$lastError,
	): mixed
	{
		if (($tagName = trim($tagName)) == '') {
			$lastError = 'BAD TAG NAME ARGUMENT...';
			return false;
		}

		if ($cacheTime < 0) {
			$lastError = 'BAD CACHE TIME ARGUMENT...';
			return false;
		}

		if (!is_callable($callbackFunction)) {
			$lastError = 'BAD CALLBACK FUNC ARGUMENT...';
			return false;
		}

		$cacheId     = self::getCacheId($tagName, $params);
		$cacheDir    = self::getCacheDir($tagName);

		// clear cache now clear folder
		if ($this->engine->request?->get('clear_cache') === 'Y' && $this->canCurrentUserDropCache()) {
			$this->cache->cleanDir($cacheDir);
		}

		$this->cache->noOutput();
		$taggedCache ??= !defined('PHPCACHER_TAGGED_CACHE_AUTOSTART') || PHPCACHER_TAGGED_CACHE_AUTOSTART === true;

		// endDataCache(false) сохраняет начальное значение vars из startDataCache().
		if (!$this->cache->startDataCache($cacheTime, $cacheId, $cacheDir, false)) {
			return $this->cache->getVars();
		}

		try {
			if ($taggedCache) {
				$this->taggedCache->startTagCache($cacheDir);
				$this->tagCacheStarted = true;
			}

			$params['cacher'] = \WeakReference::create($this);
			$data = $callbackFunction($params);
			unset($params['cacher']);

			if ($this->tagCacheStarted) {
				// Bitrix может извлечь контекст из стека до исключения при записи тегов.
				$this->tagCacheStarted = false;
				if ($data === null) {
					$this->taggedCache->abortTagCache();
				} else {
					$this->taggedCache->endTagCache();
				}
			}
		} catch (\Throwable $error) {
			if ($this->tagCacheStarted) {
				$this->tagCacheStarted = false;
				try {
					$this->taggedCache->abortTagCache();
				} catch (\Throwable) {
					// Продолжаем отмену, сохраняя исходное исключение.
				}
			}
			try {
				$this->cache->abortDataCache();
			} catch (\Throwable) {
				// Ошибка очистки не должна подменять исходное исключение.
			}
			throw $error;
		}

		if ($data === null) {
			$this->cache->abortDataCache();
			$lastError = 'NO DATA PUSH TO CACHE...';
			return false;
		}

		$this->cache->endDataCache($data);
		return $data;
	}

	/**
	 * Для кеширования объектов по id (или code) нужно их складировать в файловую систему по хешу,
	 * т.е. тег передавать в виде PhpCacher::cache('some_tag' . getCacheSubDirById($id), ...)
	 *
	 * @param int|string $id
	 * @return string
	 */
	public static function getCacheSubDirById($id): string
	{
		$id = (string)$id;
		return '/' . substr(md5($id), 2, 2) . '/' . $id;
	}

	/**
	 * Удаление кеша по тегу (через API и не только файлы удаляет)
	 *
	 * @param string $tagName
	 */
	public static function clearDirByTag(string $tagName): void
	{
		self::clearDirByTagWithOptions($tagName, null);
	}

	private static function getCacheId(string $tagName, array $params): string
	{
		return 'cacher_' . md5(serialize($params) . $tagName);
	}

	/** Удаляет один вариант cache() с теми же параметрами на выбранном движке. */
	public static function clearEntry(string $tagName, array $params = [], ?PhpCacherOptions $options = null): void
	{
		$tagName = trim($tagName);
		$path = self::getCacheDir($tagName);
		if ($path === false) {
			return;
		}
		$cacher = self::getInstance(self::resolveCacheServiceName($options));
		$cacher->cache->clean(self::getCacheId($tagName, $params), $path);
	}

	/** Очищает все варианты параметров в директории на выбранном движке. */
	public static function clearDirByTagWithOptions(string $tagName, ?PhpCacherOptions $options): void
	{
		$path = self::getCacheDir($tagName);
		if ($path === false) {
			return;
		}
		$cacher = self::getInstance(self::resolveCacheServiceName($options));
		$cacher->cache->cleanDir($path);
	}

	/**
	 * Удаление кеша по тегам из управляемого кеша
	 * @param string|array $tags
	 */
	public static function clearByManagedTags(string|array $tags): void
	{
		if (! defined("BX_COMP_MANAGED_CACHE")) {
			return;
		}
		if (! is_array($tags)) {
			$tags = [$tags];
		}
		$cacher = new self( BitrixEngine::getInstance() );
		foreach ($tags as $tag) {
			$cacher->taggedCache->clearByTag($tag);
		}
	}

	/////////////////////////////////

	/**
	 * Получить путь к папке для записи кеша
	 * путь задается относительно папки /bitrix/cache/
	 *
	 * Далее определяется каталог относительно /bitrix/cache в котором будут сохранятся файлы кеша с разными значениями $params.
	 * Важно, что этот путь начинается со слеша и им не заканчивается.
	 * При использовании в качестве кеша memcached или APC это будет критичным при сбросе кеша.
	 *
	 * @param string $tagName
	 * @return false|string
	 */
	private static function getCacheDir(string $tagName): string|false
	{
		if (($tagName = trim($tagName)) === '') {
			return false;
		}
		return '/php/' . $tagName;
	}

	/**
	 * @return bool
	 * @internal
	 */
	private function canCurrentUserDropCache(): bool
	{
		// if cacher used in init.php
		if (!is_object($this->engine->user)) {
			return true;
		}
		try {
			return $this->engine->user->isAdmin();
		} catch (\Throwable) {
			// anonymous user
			return false;
		}
	}

	/**
	 * @deprecated use PhpCacher::cache(...)
	 */
	public static function returnCacheDataAndSave($tagName, $cacheTime, $callbackFunction, array $params = [])
	{
		return self::cache($tagName, $cacheTime, $callbackFunction, '', $params);
	}

	/**
	 * Prevents output caching for a specific instance of CPHPCache.
	 * @param \CPHPCache $cache The instance of CPHPCache to disable output caching for.
	 * @return void
	 */
	public static function noOutputCacheD0(\CPHPCache $cache): void
	{
		((function () {
			$this->cache->noOutput();
		})->bindTo($cache, $cache))();
	}

} //end class


