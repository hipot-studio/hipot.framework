<?php

declare(strict_types=1);

namespace Hipot\Services;

/** Локальные справочники запроса. В воркере вызывайте clear() между заданиями. */
final class ReferenceDataCache
{
	/** @var array<int, self> */
	private static array $iblocks = [];
	private static array $userFields = [];

	/** @internal */
	public array $properties = [];
	/** @internal Индексы по ID, XML_ID и значению по умолчанию. */
	public array $enums = [];
	/** @internal Индекс по подписи с преобразованием GetNext(). */
	public array $labels = [];
	private array $elements = [];
	private array $namesById = [];
	/** @internal */
	public ?array $catalog = null;
	private array $prices = [];

	private function __construct()
	{
	}

	/** @internal */
	public static function forIblock(int $id): self
	{
		return self::$iblocks[$id] ??= new self();
	}

	/** @internal */
	public static function &userFields(): array
	{
		return self::$userFields;
	}

	public static function clear(): void
	{
		self::$iblocks = [];
		self::$userFields = [];
	}

	public static function clearIblock(int $id): void
	{
		unset(self::$iblocks[$id]);
	}

	public static function clearUserContext(): void
	{
		foreach (self::$iblocks as $cache) {
			$cache->prices = [];
		}
	}

	public static function clearProperties(?int $id = null): void
	{
		foreach (self::$iblocks as $iblockId => $cache) {
			if ($id === null || $id === $iblockId) {
				$cache->properties = $cache->enums = $cache->labels = $cache->prices = [];
			}
		}
	}

	public static function clearProperty(int $id, string $code): void
	{
		if (isset(self::$iblocks[$id])) {
			$cache = self::$iblocks[$id];
			// Карты свойств загружаются целиком для обоих режимов activeOnly.
			$cache->properties = $cache->prices = [];
			unset($cache->enums[$code], $cache->labels[$code]);
		}
	}

	public static function clearEnums(): void
	{
		foreach (self::$iblocks as $cache) {
			$cache->enums = $cache->labels = [];
		}
	}

	/** @internal Права CAN_VIEW/CAN_BUY в GetCatalogPrices зависят от групп пользователя. */
	public function prices(array $codes, callable $load): array
	{
		$groups = BitrixEngine::getCurrentUser()?->getUserGroups() ?? [2];
		$key = serialize([$codes, $groups, defined('LANGUAGE_ID') ? LANGUAGE_ID : null]);
		return $this->prices[$key] ??= $load();
	}

	/** @internal */
	public function elementId(string $name): ?int
	{
		return $this->elements[$name] ?? null;
	}

	/** @internal */
	public function rememberElement(string $name, int $id): int
	{
		$this->namesById[$id][$name] = true;
		return $this->elements[$name] = $id;
	}

	public static function forgetElement(int $elementId): void
	{
		foreach (self::$iblocks as $cache) {
			foreach ($cache->namesById[$elementId] ?? [] as $name => $_) {
				unset($cache->elements[$name]);
			}
			unset($cache->namesById[$elementId]);
		}
	}
}
