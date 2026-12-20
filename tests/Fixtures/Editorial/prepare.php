<?php

declare(strict_types=1);

// CI-only path repository binding for an exported Back; never modify its native manifest.
$target = realpath($argv[1] ?? '');
$sources = realpath($argv[2] ?? '');
$operation = $argv[3] ?? '';
if ($target === false || $sources === false || basename($target) !== 'backend'
    || !is_file(dirname($target).'/.editorial-fixture') || is_dir($target.'/vendor')
    || is_file($target.'/composer.lock')) {
    throw new RuntimeException('Fresh isolated editorial qualification workspace required.');
}
if ($operation !== 'repositories') {
    throw new RuntimeException('Unknown qualification preparation step.');
}
$file = $target.'/composer.json';
$manifest = json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
// Use the very branches requested by the candidate dependency graph. Composer
// path versions are explicit because GitHub checkouts of pinned SHAs are detached.
// All native sources remain unmodified; assert exact checkout commits in qualify.sh.
$candidateVersions = [
    'module-settings' => 'dev-feat/module-managed-settings',
    'module-languages' => 'dev-feat/visibility-write-coordination',
    'module-documents' => 'dev-feat/image-variants',
    'module-contents' => 'dev-feat/image-variants',
];
foreach (['module-auth','module-contents','module-menus','module-gdpr','module-settings','module-languages','module-documents'] as $slug) {
    $source = realpath($sources.'/'.$slug);
    $package = 'symsvel-framework/'.$slug;
    if ($source === false || !is_file($source.'/composer.json')
        || json_decode(file_get_contents($source.'/composer.json'),true,32,JSON_THROW_ON_ERROR)['name'] !== $package
        || ($manifest['require'][$package] ?? null) !== 'dev-dev') {
        throw new RuntimeException('Unexpected editorial candidate '.$slug);
    }
    $version = $candidateVersions[$slug] ?? 'dev-dev';
    if (isset($candidateVersions[$slug])) {
        $manifest['require'][$package] = $version.' as 1.0.x-dev';
    }
    // Settings was already bound by the shared maintenance preparation.
    // Replace that binding rather than leaving two competing canonical repos.
    $manifest['repositories'] = array_values(array_filter($manifest['repositories'],
        static fn (array $repo): bool => !(($repo['type'] ?? '') === 'path'
            && realpath($repo['url'] ?? '') === $source)));
    array_unshift($manifest['repositories'], ['type'=>'path','url'=>$source,
        'options'=>['symlink'=>true,'reference'=>'auto','versions'=>[$package=>$version]]]);
}
file_put_contents($file,json_encode($manifest,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
