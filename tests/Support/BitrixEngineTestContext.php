<?php

declare(strict_types=1);

namespace Tests\Support;

use Hipot\Services\BitrixEngine;
use ReflectionProperty;

/** Временная подмена Singleton без инициализации ядра и предыдущего экземпляра. */
final class BitrixEngineTestContext
{
	private bool $restored = false;

	private function __construct(
		public readonly BitrixEngine $engine,
		private readonly ?BitrixEngine $previous,
	) {
	}

	private static function instanceProperty(): ReflectionProperty
	{
		return new ReflectionProperty(BitrixEngine::class, 'instance');
	}

	public static function current(): ?BitrixEngine
	{
		return self::instanceProperty()->getValue();
	}

	public static function install(?BitrixEngine $engine = null): self
	{
		$context = new self($engine ?? new BitrixEngine(), self::current());
		self::instanceProperty()->setValue(null, $context->engine);
		return $context;
	}

	public function restore(): void
	{
		if (!$this->restored) {
			self::instanceProperty()->setValue(null, $this->previous);
			$this->restored = true;
		}
	}

	public static function run(BitrixEngine $engine, callable $callback): mixed
	{
		$context = self::install($engine);
		try {
			return $callback($engine);
		} finally {
			$context->restore();
		}
	}
}
