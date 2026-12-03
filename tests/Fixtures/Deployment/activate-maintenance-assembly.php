<?php

declare(strict_types=1);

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
    if (file_exists($root.'/config/routes/documents.yaml')) {
        throw new RuntimeException('Documents must not publish a generic route import.');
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
