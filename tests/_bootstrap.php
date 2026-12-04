<?php
// This is global bootstrap for autoloading
$autoloader = require __DIR__.'/../vendor/autoload.php';
$autoloader->addClassMap([
    'Functional\CestAbstract' => __DIR__ . '/Functional/CestAbstract.php',
    'Functional\StationFilesCestAbstract' => __DIR__ . '/Functional/StationFilesCestAbstract.php',
]);

// Strip "final" and "readonly" from these classes at test runtime so tests can mock them.
DG\BypassFinals::allowPaths([
    '*/backend/src/Entity/Repository/*',
    '*/backend/src/Radio/AutoDJ/RemoteUrl/RemoteUrlResolver.php',
    '*/backend/src/Radio/AutoDJ/RemoteUrl/RemoteStreamProbe.php',
]);
DG\BypassFinals::enable(bypassReadOnly: true, bypassFinal: true);

if (!function_exists('__')) {
    Gettext\TranslatorFunctions::register(new Gettext\Translator());
}

// Clear output directory
function rrmdir($dir)
{
    if (is_dir($dir)) {
        $objects = array_diff(scandir($dir, SCANDIR_SORT_NONE) ?: [], ['.', '..', '.gitignore']);
        foreach ($objects as $object) {
            if (is_dir($dir . '/' . $object)) {
                rrmdir($dir . '/' . $object);
            } else {
                unlink($dir . '/' . $object);
            }
        }
        reset($objects);
        @rmdir($dir);
    }
}

rrmdir(__DIR__ . '/_output');
