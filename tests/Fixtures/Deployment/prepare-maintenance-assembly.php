<?php

declare(strict_types=1);

$target = realpath($argv[1] ?? '');
if ($target === false || is_file($target.'/composer.lock') || is_dir($target.'/vendor')) {
    throw new RuntimeException('Fresh isolated native Back fixture required.');
}
$manifest = json_decode((string) file_get_contents($target.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
$pins = [
    'core' => [$argv[2] ?? '', 'db417c3bbf0611e23eedaf4a048c514bca15017d'],
    'tooling' => [$argv[3] ?? '', '5e554fa8723ba31bfb35baf49f3670eabc685c02'],
    'module-settings' => [$argv[4] ?? '', '68f9da5327eab442220ecdc92ef40f9d55a380ef'],
];
foreach ($pins as $slug => [$source, $sha]) {
    $source = realpath($source);
    if ($source === false || !is_file($source.'/composer.json')) {
        throw new RuntimeException('Missing pinned source '.$slug);
    }
    $process = proc_open(['git', '-C', $source, 'rev-parse', 'HEAD'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Unable to verify pinned revision.');
    $actual = trim(stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $actual !== $sha) {
        throw new RuntimeException('Unexpected source revision '.$slug);
    }
    $package = 'symsvel-framework/'.$slug;
    array_unshift($manifest['repositories'], [
        'type' => 'path', 'url' => $source,
        'options' => ['symlink' => true, 'versions' => [$package => 'dev-dev']],
    ]);
}
// Match the existing isolated native module qualification.
$manifest['config']['allow-plugins'] = ['symfony/runtime' => true, '*' => false];
file_put_contents($target.'/composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
