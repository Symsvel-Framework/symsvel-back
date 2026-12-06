<?php

declare(strict_types=1);

$target = realpath($argv[1] ?? '');
if ($target === false || is_file($target.'/composer.lock') || is_dir($target.'/vendor')) {
    throw new RuntimeException('Fresh isolated native Back fixture required.');
}
$manifest = json_decode((string) file_get_contents($target.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$sources = [
    'core' => $argv[2] ?? '',
    'tooling' => $argv[3] ?? '',
    'module-settings' => $argv[4] ?? '',
];
if (isset($argv[5])) {
    $sources['module-documents'] = $argv[5];
    $manifest['require']['symsvel-framework/module-documents'] = 'dev-dev';
}
foreach ($sources as $slug => $source) {
    $source = realpath($source);
    if ($source === false || !is_file($source.'/composer.json')) {
        throw new RuntimeException('Missing qualification source '.$slug);
    }
    $process = proc_open(['git', '-C', $source, 'rev-parse', 'HEAD'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Unable to verify source revision.');
    $actual = trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || !preg_match('/^[a-f0-9]{40}$/D', $actual)) {
        throw new RuntimeException('Unexpected source revision '.$slug);
    }
    echo $slug.' dev '.$actual."\n";
    $package = 'symsvel-framework/'.$slug;
    array_unshift($manifest['repositories'], [
        'type' => 'path', 'url' => $source,
        'options' => ['symlink' => true, 'reference' => 'auto', 'versions' => [$package => 'dev-dev']],
    ]);
}
// Match the existing isolated native module qualification.
$manifest['config']['allow-plugins'] = ['symfony/runtime' => true, '*' => false];
file_put_contents($target.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
