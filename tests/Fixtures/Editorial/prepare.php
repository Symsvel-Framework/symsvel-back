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

// Native dev integration will replace temporary cross-draft pins with dev-dev.
// Test that projected graph only in disposable Git checkout copies. Refuse any
// unexpected input constraint; never weaken the other package requirements.
if ($operation === 'normalize') {
    $settings = 'dev-feat/module-managed-settings#982c4d41e69631435c72f54674bbed278652b6ec';
    $pins = [
        'module-languages' => ['module-settings' => $settings.' as 1.0.x-dev'],
        'module-documents' => ['module-settings' => $settings],
        'module-contents' => [
            'module-settings' => $settings.' as 1.0.x-dev',
            'module-languages' => 'dev-feat/visibility-write-coordination#eaf8c321e90bf022aa2a0a98af434388b793e039 as 1.0.x-dev',
            'module-documents' => 'dev-feat/image-variants#22f8de0630d9f6886ca53826826a7d28ce6a6207 as 1.0.x-dev',
        ],
    ];
    foreach ($pins as $slug => $dependencies) {
        $directory = $sources.'/'.$slug;
        if (is_link($directory) || realpath($directory) !== $directory
            || !is_dir($directory.'/.git') || is_link($directory.'/composer.json')) {
            throw new RuntimeException('Unexpected isolated candidate '.$slug);
        }
        $file = $directory.'/composer.json';
        $manifest = json_decode((string) file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        foreach ($dependencies as $dependency => $constraint) {
            $package = 'symsvel-framework/'.$dependency;
            if (($manifest['require'][$package] ?? null) !== $constraint) {
                throw new RuntimeException('Unexpected candidate constraint '.$slug.' '.$package);
            }
            $manifest['require'][$package] = 'dev-dev'.(str_ends_with($constraint,' as 1.0.x-dev') ? ' as 1.0.x-dev' : '');
        }
        if (file_put_contents($file,json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n") === false) {
            throw new RuntimeException('Cannot write isolated candidate manifest '.$slug);
        }
    }
    exit(0);
}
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
