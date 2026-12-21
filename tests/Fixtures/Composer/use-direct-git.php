<?php

declare(strict_types=1);

// Only mutate the disposable Actions checkout before Composer rewrites the lock.
if (getenv('GITHUB_ACTIONS') !== 'true' || realpath((string) getenv('GITHUB_WORKSPACE')) !== getcwd()) {
    throw new RuntimeException('Run only in the GitHub Actions workspace.');
}

$manifest = json_decode((string) file_get_contents('composer.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($manifest['repositories'] as $index => $repository) {
    if (($repository['type'] ?? '') === 'vcs'
        && str_starts_with($repository['url'] ?? '', 'https://github.com/Symsvel-Framework/symsvel-')) {
        $manifest['repositories'][$index]['type'] = 'git';
    }
}
if (file_put_contents('composer.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false) {
    throw new RuntimeException('Cannot prepare Composer integration sources.');
}
