<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

$root = realpath($argv[1] ?? '');
if ($root === false || !is_file($root.'/.symsvel/bundles.php') || !is_link($root.'/vendor/symsvel-framework/module-settings')) {
    throw new RuntimeException('Isolated prepared native bundle map required.');
}
require $root.'/vendor/autoload.php';
$bundles = require $root.'/config/bundles.php';
$native = require $root.'/.symsvel/bundles.php';
foreach ($native as $bundle) {
    $bundles[$bundle] = ['all' => true];
}
foreach ([\SymSvel\Module\Settings\SettingsBundle::class, \SymSvel\Module\Auth\AuthBundle::class, \SymSvel\Module\Admins\AdminsBundle::class] as $required) {
    if (!in_array($required, $native, true)) throw new RuntimeException('Missing native bundle '.$required);
}
if (is_file($root.'/vendor/symsvel-framework/module-documents/composer.json')) {
    if (!in_array(\SymSvel\Module\Documents\DocumentsBundle::class, $native, true)) {
        throw new RuntimeException('Missing native Documents bundle.');
    }
    // Tooling adds a generated header for path packages. Check the parsed
    // import against both the actual recipe and the allowed controller scope.
    $package = 'symsvel-framework/module-documents';
    $relative = 'config/routes/documents.yaml';
    $recipe = json_decode((string) file_get_contents($root.'/vendor/'.$package.'/recipe/recipe.json'), true, 32, JSON_THROW_ON_ERROR);
    $lines = $recipe['manifests'][$package]['files'][$relative]['contents'] ?? null;
    $expected = ['documents' => [
        'resource' => [
            'path' => '../../vendor/'.$package.'/back/src/Controller/',
            'namespace' => 'SymSvel\\Module\\Documents\\Controller',
        ],
        'type' => 'attribute',
    ]];
    if (!is_array($lines) || !array_is_list($lines) || Yaml::parse(implode("\n", $lines)) !== $expected) {
        throw new RuntimeException($package.'/recipe/recipe.json#'.$relative);
    }
    $import = $root.'/'.$relative;
    // With Flex disabled, archive installs need the recipe copied here.
    // Tooling owns path installs. Never repair a missing generated import.
    if (!is_link($root.'/vendor/'.$package) && !file_exists($import) && !is_link($import)) {
        if (false === file_put_contents($import, implode("\n", $lines))) {
            throw new RuntimeException($import);
        }
    }
    if (is_link($import) || !is_file($import) || Yaml::parseFile($import) !== $expected) {
        throw new RuntimeException($import.' != '.$package.'/recipe/recipe.json#'.$relative);
    }
}
file_put_contents($root.'/config/bundles.php', "<?php\n\nreturn ".var_export($bundles, true).";\n");

// Flex is disabled in this isolated workspace. Use the actual declared imports
// and the same vendor-relative paths as the native path-repository bridge.
foreach (['settings', 'auth', 'admins'] as $slug) {
    $path = $root.'/config/routes/'.$slug.'.yaml';
    if (is_file($path)) continue;
    $package = 'symsvel-framework/module-'.$slug;
    $recipe = json_decode((string) file_get_contents($root.'/vendor/'.$package.'/recipe/recipe.json'), true, 32, JSON_THROW_ON_ERROR);
    $lines = $recipe['manifests'][$package]['files']['config/routes/'.$slug.'.yaml']['contents'] ?? null;
    if (!is_array($lines) || !in_array('    type: attribute', $lines, true)) {
        throw new RuntimeException('Missing native route recipe '.$slug);
    }
    $content = preg_replace("~@[^/'\"]+/src/Controller/~", '../../vendor/'.$package.'/back/src/Controller/', implode("\n", $lines));
    if (!is_string($content) || !str_contains($content, '../../vendor/'.$package.'/back/src/Controller/')) {
        throw new RuntimeException('Unexpected native route import '.$slug);
    }
    file_put_contents($path, $content."\n");
}
