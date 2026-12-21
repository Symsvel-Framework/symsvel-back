<?php

declare(strict_types=1);

// CI-only path repository binding for an exported Back; never modify its native manifest.
$target = realpath($argv[1] ?? '');
$sources = realpath($argv[2] ?? '');
$operation = $argv[3] ?? '';
if ($target === false || $sources === false || basename($target) !== 'backend'
    || !is_file(dirname($target).'/.editorial-fixture') || is_dir($target.'/vendor')
    || is_file($target.'/composer.lock')
    || $sources !== dirname($target).'/candidate-sources') {
    throw new RuntimeException('Fresh isolated editorial qualification workspace required.');
}

// The candidate manifests now resolve the same native dev graph as the CLI.
if ($operation !== 'repositories') {
    throw new RuntimeException('Unknown qualification preparation step.');
}
$file = $target.'/composer.json';
$manifest = json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
foreach (['module-auth','module-contents','module-menus','module-gdpr','module-settings','module-languages','module-documents'] as $slug) {
    $source = realpath($sources.'/'.$slug);
    $package = 'symsvel-framework/'.$slug;
    if ($source === false || !is_file($source.'/composer.json')
        || json_decode(file_get_contents($source.'/composer.json'),true,32,JSON_THROW_ON_ERROR)['name'] !== $package
        || ($manifest['require'][$package] ?? null) !== 'dev-dev') {
        throw new RuntimeException('Unexpected editorial candidate '.$slug);
    }
    // Settings was already bound by shared maintenance preparation.
    $manifest['repositories'] = array_values(array_filter($manifest['repositories'],
        static fn (array $repo): bool => !(($repo['type'] ?? '') === 'path'
            && realpath($repo['url'] ?? '') === $source)));
    array_unshift($manifest['repositories'], ['type'=>'path','url'=>$source,
        'options'=>['symlink'=>true,'reference'=>'auto','versions'=>[$package=>'dev-dev']]]);
}
file_put_contents($file,json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
