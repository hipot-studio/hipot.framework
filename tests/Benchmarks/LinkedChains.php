<?php

declare(strict_types=1);

use Hipot\IbAbstractLayer\IblockElemLinkedChains as Chains;

if (PHP_SAPI !== 'cli') {
	exit;
}
require dirname(__DIR__) . '/bootstrap/bitrix.php';
require_once dirname(__DIR__) . '/Support/ChainProbe.php';
Bitrix\Main\Loader::requireModule('iblock');

$multi = in_array('--multi', $argv, true);
$byIds = in_array('--ids', $argv, true);
$limit = $multi ? 200 : 101;
$offers = ChainProbe::offers($limit);
if (count($offers) !== $limit) {
	throw new RuntimeException("Недостаточно активных предложений, требуется $limit.");
}
echo 'PHP ', PHP_VERSION, ' IDs sha256 ', hash('sha256', json_encode(array_keys($offers))), PHP_EOL;
echo "N depth mode total fields metadata enum median_ms p95_ms peak_KiB_median\n";
$cases = $multi ? [[100, 2], [200, 2], [500, 2]] : [[1, 2], [10, 2], [99, 1], [100, 1], [100, 2], [101, 2]];
foreach ($cases as [$n, $depth]) {
	$rows = array_slice($offers, 0, $n, true);
	$input = ChainProbe::links(array_keys($rows));
	if ($byIds && $n === 500) {
		continue;
	}
	if ($n === 500) {
		// Пять одинаковых пакетов для проверки повторного использования вариантов.
		$rows = array_merge(...array_fill(0, 5, array_slice($offers, 0, 100)));
	}
	$runs = [
		'loop'  => static function () use ($input, $depth) {
			$builder = new Chains();
			$builder->init($depth);
			$output = $input;
			foreach ($input as $id => $_) {
				$output[$id]['LINK']['CHAIN'] = $builder->getChains_r($id);
			}
			return $output;
		},
		'batch' => static function () use ($input, $depth) {
			$output = $input;
			(new Chains())->attachChains($output, $depth);
			return $output;
		},
		'props' => static fn() => iterator_to_array(Chains::withElementProperties($rows)),
		'page'  => static fn() => iterator_to_array(Chains::withElementProperties($rows, false, new Chains(), $depth)),
	];
	if ($n === 500) {
		unset($runs['loop'], $runs['batch']);
	} elseif (!$byIds && $runs['loop']() !== $runs['batch']()) {
		throw new RuntimeException("Расхождение при N=$n depth=$depth");
	} elseif ($multi) {
		unset($runs['loop']);
	}
	if ($byIds) {
		$ids = array_keys($rows);
		$runs = [
			'single' => static function () use ($ids, $depth) {
				$builder = new Chains();
				$builder->init($depth);
				return array_map($builder->getChains_r(...), $ids);
			},
			'ids'    => static function () use ($ids, $depth) {
				$builder = new Chains();
				$builder->init($depth);
				return $builder->getChainsByIds($ids);
			},
		];
		if ($runs['single']() !== $runs['ids']()) {
			throw new RuntimeException("Расхождение getChainsByIds при N=$n depth=$depth");
		}
	}
	$times = $memory = $sql = [];
	foreach ($runs as $key => $run) {
		$run();
		$sql[$key] = ChainProbe::sql($run);
	}
	for ($i = 0; $i < 30; $i++) {
		foreach ($i % 2 ? array_reverse($runs) : $runs as $key => $run) {
			gc_collect_cycles();
			memory_reset_peak_usage();
			$base = memory_get_usage();
			$start = hrtime(true);
			$result = $run();
			$times[$key][] = (hrtime(true) - $start) / 1e6;
			$memory[$key][] = (memory_get_peak_usage() - $base) / 1024;
			unset($result);
		}
	}
	foreach ($times as $key => $ms) {
		sort($ms);
		sort($memory[$key]);
		printf("%d %d %s %s %.3f %.3f %.1f\n", $n, $depth, $key, implode(' ', $sql[$key]),
			($ms[14] + $ms[15]) / 2, $ms[28], ($memory[$key][14] + $memory[$key][15]) / 2);
	}
}
