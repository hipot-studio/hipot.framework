<?php

declare(strict_types=1);

namespace Hipot\BitrixUtils\Iblock;

/** @internal Состояние одной группы вложенных обновлений. */
final class IblockUpdateContext
{
	/** @var array<int, int> */
	public array $depth = [];
	/** @var array<int, true> */
	public array $affected = [];
	public bool $indexing = false;
	public bool $sku = false;
}
