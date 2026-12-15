<?php

declare(strict_types=1);

namespace Hipot\BitrixUtils\Iblock;

use Bitrix\Catalog\Product\Sku;
use Bitrix\Iblock\PropertyIndex\Manager;
use Bitrix\Main\Loader;
use CIBlock;
use Throwable;

/** @internal Счётчики SKU и индексации общие, регистрация тегов отключается по инфоблоку. */
final class IblockUpdateScope
{
	private static ?IblockUpdateContext $current = null;

	public static function run(int $id, callable $callback): mixed
	{
		self::begin($id);
		$failure = null;
		try {
			return $callback();
		} catch (Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			self::finish($id, $failure);
		}
	}

	public static function begin(int $id): void
	{
		$context = self::$current ??= new IblockUpdateContext();
		if (isset($context->depth[$id])) {
			$context->depth[$id]++;
			return;
		}
		try {
			if (!$context->depth) {
				$catalog = Loader::includeModule('catalog');
				Manager::enableDeferredIndexing();
				$context->indexing = true;
				if ($catalog) {
					Sku::enableDeferredCalculation();
					$context->sku = true;
				}
			}
			CIBlock::disableTagCache($id);
			$context->depth[$id] = 1;
			$context->affected[$id] = true;
		} catch (Throwable $error) {
			if (!$context->depth) {
				self::$current = null;
				self::release($context, $error);
			}
			throw $error;
		}
	}

	public static function finish(int $id, ?Throwable $failure = null): void
	{
		$context = self::$current;
		if (!isset($context->depth[$id]) || --$context->depth[$id] > 0) {
			return;
		}
		unset($context->depth[$id]);
		$error = $failure;
		self::attempt(static fn() => CIBlock::enableTagCache($id), $error);
		if (!$context->depth) {
			self::$current = null;
			self::release($context, $error);
		}
		if ($failure === null && $error !== null) {
			throw $error;
		}
	}

	private static function release(IblockUpdateContext $context, ?Throwable &$error): void
	{
		foreach ($context->affected as $id => $_) {
			self::attempt(static fn() => CIBlock::clearIblockTagCache($id), $error);
		}
		if ($context->sku) {
			self::attempt(static function () use ($context) {
				Sku::disableDeferredCalculation();
				if ($context->affected && !Sku::usedDeferredCalculation()) {
					Sku::calculate();
				}
			}, $error);
		}
		if ($context->indexing) {
			self::attempt(static function () use ($context, &$error) {
				Manager::disableDeferredIndexing();
				if (!Manager::usedDeferredIndexing()) {
					foreach ($context->affected as $id => $_) {
						self::attempt(static fn() => Manager::runDeferredIndexing($id), $error);
					}
				}
			}, $error);
		}
	}

	private static function attempt(callable $operation, ?Throwable &$error): void
	{
		try {
			$operation();
		} catch (Throwable $exception) {
			$error ??= $exception;
		}
	}
}
