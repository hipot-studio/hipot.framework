<?php

namespace Hipot\BitrixUtils;

/** null наследует глобальную настройку. Пустое имя службы выбирает стандартный кеш. */
final readonly class PhpCacherOptions
{
	public function __construct(
		public ?bool $taggedCache = null,
		public ?string $cacheServiceName = null,
	) {
	}
}
