<?php

declare(strict_types=1);

namespace Bitrix\Iblock\PropertyIndex;

final class Manager
{
	public static int $depth = 0;
	public static array $runs = [];

	public static function enableDeferredIndexing(): void
	{
		self::$depth++;
	}

	public static function disableDeferredIndexing(): void
	{
		self::$depth--;
	}

	public static function usedDeferredIndexing(): bool
	{
		return self::$depth > 0;
	}

	public static function runDeferredIndexing(int $id): void
	{
		self::$runs[] = $id;
	}
}

namespace Bitrix\Catalog\Product;

final class Sku
{
	public static int $depth = 0;
	public static string $fail = '';
	public static int $runs = 0;

	public static function enableDeferredCalculation(): void
	{
		if (self::$fail === 'begin') {
			throw new \RuntimeException('begin');
		}
		self::$depth++;
	}

	public static function disableDeferredCalculation(): void
	{
		self::$depth--;
	}

	public static function usedDeferredCalculation(): bool
	{
		return self::$depth > 0;
	}

	public static function calculate(): void
	{
		self::$runs++;
		if (self::$fail === 'calculate') {
			throw new \RuntimeException('calculate');
		}
	}
}
