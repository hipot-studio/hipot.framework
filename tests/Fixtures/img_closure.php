<?php
declare(strict_types=1);

use Hipot\Utils\Img;

// Имитируем установку Img без автозагрузчика Composer.
require_once dirname(__DIR__, 2) . '/src/lib/classes/Hipot/Utils/Img.php';

$class = new ReflectionClass(Img::class);
$img = $class->newInstanceWithoutConstructor();
$class->getProperty('config')->setValue($img, []);
$method = $class->getMethod('getConfigPathPostfix');
$key = static fn(Closure $callback): string => md5(serialize(
	$method->invoke($img, ['/photo.jpg', 100, 80, Img::M_CROP, false, $callback])
));
$overlay = static function (string $path, string $position): Closure {
	return static fn(Img $img) => Img::insertOverlay($img, $path, $position);
};
$first = static fn() => 1;
$second = static fn() => 2;
[$left, $right] = [static fn() => 1, static fn() => 2];
$capture = static function ($value): Closure {
	return static fn() => $value;
};
$opaque = $capture(static fn() => 1);
$recursive = [];
$recursive[] = &$recursive;

echo json_encode([
	'opis'      => function_exists('Opis\\Closure\\serialize'),
	'overlay'   => $key($overlay('logo.png', 'center')),
	'otherPath' => $key($overlay('mark.png', 'center')),
	'otherPos'  => $key($overlay('logo.png', 'bottom')),
	'lines'     => [$key($first), $key($second)],
	'sameLine'  => [$key($left), $key($right)],
	'arrays'    => [$key($capture(['x' => 1])), $key($capture(['x' => '1']))],
	'opaque'    => [$key($opaque), $key($opaque), $key($capture($recursive))],
], JSON_THROW_ON_ERROR);
