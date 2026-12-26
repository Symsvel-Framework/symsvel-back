<?php

declare(strict_types=1);

namespace App\Setup;

use Symfony\Component\Process\Process;

/**
 * Per-installation first-deploy metadata. No GitHub token is persisted.
 * Production files are not committed to a project's Git repository.
 */
final class ProductionSetupConfig
{
    public function suggestions(string $backend): array
    {
        $defaults = ['bo' => '', 'app' => '', 'front' => ''];
        try {
            $process = new Process(['git', '-C', $backend, 'remote', 'get-url', 'origin']);
            $process->setTimeout(5);
            $process->run();
            if (!$process->isSuccessful()) {
                return $defaults;
            }
            $origin = trim($process->getOutput());
        } catch (\Throwable) {
            // Git may be unavailable in PHP-FPM's PATH even when SSH can use it.
            return $defaults;
        }
        if (!preg_match('~^(?:https://github\.com/|git@github\.com:)([A-Za-z0-9-]+)/[A-Za-z0-9_.-]+(?:\.git)?/?$~D', $origin, $match)) {
            return $defaults;
        }
        $prefix = 'https://github.com/'.$match[1].'/';
        return ['bo' => $prefix.'bo', 'app' => $prefix.'app', 'front' => $prefix.'front'];
    }

    public function normalizeRepository(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (!preg_match('~^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9_.-]+)/?$~D', $url, $matches)) {
            throw new \InvalidArgumentException('Dépôt GitHub invalide : utilisez https://github.com/compte/depot.');
        }
        $name = preg_replace('/\.git$/', '', $matches[2]);
        if ($name === '' || $name === '.' || $name === '..') {
            throw new \InvalidArgumentException('Nom de dépôt invalide.');
        }
        return 'https://github.com/'.$matches[1].'/'.$name;
    }

    /** @return array<string, string> */
    public function suggestedDeploymentPaths(string $backend): array
    {
        $canonical = realpath($backend);
        if ($canonical === false || !is_dir($canonical) || is_link($backend)) {
            throw new \RuntimeException('Unable to determine canonical backend directory.');
        }
        $root = rtrim(dirname($canonical), '/');
        return ['bo' => $root.'/bo', 'app' => $root.'/app', 'front' => $root.'/front'];
    }

    /** @return array<string, string> */
    public function deploymentPaths(string $backend, array $repositories, array $submitted, bool $separate): array
    {
        $defaults = $this->suggestedDeploymentPaths($backend);
        $canonical = (string) realpath($backend);
        $paths = [];
        $seenRepositories = [];
        foreach ($defaults as $scope => $default) {
            $repo = $repositories[$scope] ?? '';
            if ($repo === '') {
                continue;
            }
            $field = 'deploy_path_'.$scope;
            $normalizedRepo = strtolower($this->normalizeRepository($repo));
            if (in_array($normalizedRepo, $seenRepositories, true)) {
                throw new SetupFormError('repository_duplicate', ['repo_'.$scope]);
            }
            $seenRepositories[] = $normalizedRepo;
            $path = SetupForm::check('deployment_path', [$field], static function () use ($separate, $submitted, $scope, $default): string {
                $path = $separate ? ($submitted[$scope] ?? '') : $default;
                if (!is_string($path)) {
                    throw new \InvalidArgumentException('Invalid path.');
                }
                $path = rtrim(trim($path), '/');
                if (preg_match('~^/[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)+$~D', $path) !== 1
                    || $path === '/var/www' || $path === '/var/www/example'
                    || str_starts_with($path, '/var/www/example/')
                    || preg_match('~/(?:\.|\.\.)(?:/|$)~D', $path) === 1) {
                    throw new \InvalidArgumentException('Invalid static publication path.');
                }
                return $path;
            });
            foreach ([$canonical, dirname($canonical).'/storage', dirname($canonical).'/.symsvel', ...array_values($paths)] as $other) {
                if ($path === $other || str_starts_with($path.'/', $other.'/') || str_starts_with($other.'/', $path.'/')) {
                    throw new SetupFormError('deployment_path_conflict', [$field]);
                }
            }
            // On the shared host, refuse existing symlink aliases or source checkouts.
            if ((!$separate || $path === $default) && (is_link($path) || (file_exists($path) && (!is_dir($path) || realpath($path) !== $path))
                || file_exists($path.'/.git') || is_link($path.'/.git'))) {
                throw new SetupFormError('deployment_path_conflict', [$field]);
            }
            $paths[$scope] = $path;
        }
        return $paths;
    }

    /** @param array<string, string> $repositories */
    public function save(string $workspace, array $repositories, array $deploymentPaths = []): void
    {
        $normalized = [];
        foreach (['bo', 'app', 'front'] as $name) {
            $normalized[$name] = $this->normalizeRepository((string) ($repositories[$name] ?? ''));
        }
        $directory = $workspace.'/.symsvel';
        $file = $directory.'/production.json';
        if (is_link($directory) || !is_dir($directory) || is_link($file) || (file_exists($file) && !is_file($file))) {
            throw new \RuntimeException('Invalid production configuration directory.');
        }
        $temporary = tempnam($directory, '.production-');
        if ($temporary === false) {
            throw new \RuntimeException('Unable to prepare production configuration.');
        }
        try {
            $json = json_encode(['schema' => 1, 'repositories' => $normalized, 'deployment_paths' => $deploymentPaths], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
            if (!chmod($temporary, 0600) || file_put_contents($temporary, $json) === false || !rename($temporary, $file)) {
                throw new \RuntimeException('Unable to save production configuration.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @return array<string, string>|null */
    public function read(string $workspace): ?array
    {
        return $this->readData($workspace)['repositories'] ?? null;
    }

    /** @return array<string, string> */
    public function readDeploymentPaths(string $workspace): array
    {
        $data = $this->readData($workspace);
        return is_array($data['deployment_paths'] ?? null) ? $data['deployment_paths'] : [];
    }

    private function readData(string $workspace): ?array
    {
        $directory = $workspace.'/.symsvel';
        $file = $directory.'/production.json';
        if (is_link($directory) || is_link($file)) {
            throw new \RuntimeException('Symlinked production configuration refused.');
        }
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !is_array($data['repositories'] ?? null)) {
            throw new \RuntimeException('Invalid production configuration.');
        }
        return $data;
    }
}
