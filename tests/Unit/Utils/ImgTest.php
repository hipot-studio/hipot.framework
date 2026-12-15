<?php
declare(strict_types=1);

use Hipot\Utils\Img;

function imgFallbackKeys(): array
{
	$process = proc_open(
		[PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/img_closure.php'],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes,
	);
	if (!is_resource($process)) {
		throw new RuntimeException('Cannot start Img fixture');
	}
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0, $error);
	return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

it('keeps overlay keys stable across processes and separates paths and positions without Opis', function () {
	$keys = imgFallbackKeys();
	expect($keys['opis'])->toBeFalse()
		->and($keys['overlay'])->toBe(imgFallbackKeys()['overlay'])
		->and($keys['overlay'])->not->toBe($keys['otherPath'])
		->and($keys['overlay'])->not->toBe($keys['otherPos']);
});

it('isolates ambiguous callbacks and preserves captured value types without Opis', function () {
	$keys = imgFallbackKeys();
	foreach (['lines', 'sameLine', 'arrays'] as $case) {
		expect($keys[$case][0])->not->toBe($keys[$case][1]);
	}
	expect($keys['opaque'][0])->toBe($keys['opaque'][1])
		->and($keys['opaque'][0])->not->toBe($keys['opaque'][2]);
});

it('preserves the Opis representation and named callbacks', function () {
	$class = new ReflectionClass(Img::class);
	$img = $class->newInstanceWithoutConstructor();
	$class->getProperty('config')->setValue($img, []);
	$callback = static fn() => 42;
	$args = $class->getMethod('getConfigPathPostfix')->invoke($img, [$callback, 'trim', null]);
	expect($args[0])->toBe(\Opis\Closure\serialize($callback))
		->and($args[1])->toBe('trim')
		->and($args[2])->toBeNull();
});
