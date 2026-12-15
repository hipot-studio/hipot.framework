<?php

declare(strict_types=1);

use Hipot\BitrixUtils\Iblock\PropertyLoadContext;
use Hipot\IbAbstractLayer\IblockElemLinkedChains as Chains;

if (PHP_SAPI !== 'cli') {
	exit;
}
require dirname(__DIR__) . '/bootstrap/bitrix.php';
require_once dirname(__DIR__) . '/Support/ChainProbe.php';
Bitrix\Main\Loader::requireModule('iblock');

/** Прогрев и SQL отдельно. Время и память измеряем с удержанием результата. */
function profileChains(string $name, array $cases, bool $compare = true): void
{
	$reference = null;
	$time = $memory = $sql = [];
	foreach ($cases as $key => $run) {
		$result = $run();
		if ($compare && $reference !== null && $reference !== $result) {
			throw new RuntimeException("Расхождение $name $key");
		}
		$reference = $result;
		$sql[$key] = ChainProbe::sql($run)['total'];
	}
	unset($reference, $result);
	for ($i = 0; $i < 30; $i++) {
		foreach ($i % 2 ? array_reverse($cases, true) : $cases as $key => $run) {
			gc_collect_cycles();
			memory_reset_peak_usage();
			$base = memory_get_usage();
			$start = hrtime(true);
			$result = $run();
			$elapsed = hrtime(true) - $start;
			$peak = memory_get_peak_usage() - $base;
			unset($result);
			$time[$key][] = $elapsed / 1e6;
			$memory[$key][] = $peak / 1024;
		}
	}
	foreach ($time as $key => $ms) {
		sort($ms);
		sort($memory[$key]);
		printf("%s %s %d %.3f %.3f %.1f\n", $name, $key, $sql[$key],
			($ms[14] + $ms[15]) / 2, $ms[28], ($memory[$key][14] + $memory[$key][15]) / 2);
	}
}

echo 'PHP ', PHP_VERSION, " scenario size SQL median_ms p95_ms peak_KiB\n";
if (!in_array('--depth', $argv, true)) {
	$offers = ChainProbe::offers(285);
	if (count($offers) !== 285) {
		throw new RuntimeException('Нужно 285 активных предложений');
	}
	echo hash('sha256', json_encode(array_keys($offers))), PHP_EOL;
	$links = ChainProbe::links(array_keys($offers));
	$rows = array_slice(array_merge(array_values($offers), array_values($offers)), 0, 500);
	$attach = new ReflectionMethod(Chains::class, 'attachChainsWithContext');
	$batch = new ReflectionMethod(Chains::class, 'loadPropertyBatch');
	$roots = $page = $first = $stream = [];
	foreach ([50, 100, 200, 285, 500] as $size) {
		$roots[$size] = static function () use ($links, $attach, $size) {
			$output = $links;
			$attach->invokeArgs(new Chains(), [&$output, 2, new PropertyLoadContext($size)]);
			return $output;
		};
		$read = static function () use ($rows, $batch, $size) {
			$context = new PropertyLoadContext($size);
			$builder = new Chains();
			$chunk = [];
			foreach ($rows as $index => $item) {
				$chunk[$index] = $item;
				if (count($chunk) === $size) {
					yield from $batch->invoke(null, $chunk, $context, false, $builder, 2);
					$chunk = [];
				}
			}
			yield from $batch->invoke(null, $chunk, $context, false, $builder, 2);
		};
		$page[$size] = static fn() => iterator_to_array($read());
		$first[$size] = static fn() => $read()->current();
		$stream[$size] = static function () use ($read) {
			$total = 0;
			foreach ($read() as $row) {
				$total += count($row['PROPERTIES']);
			}
			return $total;
		};
	}
	$expected = iterator_to_array(Chains::withElementProperties($rows, false, new Chains(), 2));
	if ($expected !== $page[100]()) {
		throw new RuntimeException('Результат стенда отличается от withElementProperties');
	}
	unset($expected);
	profileChains('roots285', $roots);
	profileChains('page500', $page);
	profileChains('stream500', $stream);
	profileChains('first', $first);
}

// Общие потомки на каждом уровне. В кеше не более двух узлов на уровень.
foreach ([1, 2] as $width) {
	$nodes = [];
	for ($level = 0; $level < 12; $level++) {
		for ($i = 1; $i <= $width; $i++) {
			$id = $level * $width + $i;
			$fields = [];
			if ($level < 11) {
				for ($j = 1; $j <= $width; $j++) {
					$fields['LINK' . $j] = [
						'ID'            => $j,
						'PROPERTY_TYPE' => 'E',
						'VALUE'         => ($level + 1) * $width + $j,
					];
				}
			}
			$nodes[$id] = ['ID' => $id, 'NAME' => "Node $id", 'PROPERTIES' => $fields];
		}
	}
	$builder = new Chains();
	(new ReflectionProperty(Chains::class, 'nodes'))->setValue($builder, [serialize([]) => $nodes]);
	foreach ([1, 3, 5, 8, 10, 12] as $depth) {
		$builder->init($depth);
		profileChains("width$width-depth$depth", [
			'array'  => static fn() => $builder->getChains_r(1),
			'object' => static fn() => Chains::chainArrayToChainObject($builder->getChains_r(1)),
		], false);
	}
}
