<?php

declare(strict_types=1);

namespace App\Setup;

use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Configure the current project Back only, using the qualified HTTP identity. */
final class ProductionBackendCdConfiguration
{
    public function __construct(private readonly ?HttpClientInterface $client = null)
    {
    }

    /** @return array{DEPLOY_PATH: string, HEALTH_URL: string, RUNTIME_USER: string} */
    public function values(string $backend, string $origin, string $runtimeUser): array
    {
        $path = realpath($backend);
        if ($path === false || is_link($backend) || !is_dir($path)
            || $path === '/var/www/example/backend'
            || preg_match('~^/[A-Za-z0-9._/-]+$~D', $path) !== 1) {
            throw new \RuntimeException('Backend CD: deployment path is not a supported canonical directory.');
        }
        // Reuse the Setup origin validation, rather than accepting a URL from a request.
        try {
            $origin = (new ProjectUrlMapping())->normalize(['back' => $origin, 'bo' => $origin], true)['back'];
        } catch (\Throwable) {
            throw new \RuntimeException('Backend CD: invalid configured Back origin.');
        }
        if ($origin === 'https://api.example.com') {
            throw new \RuntimeException('Backend CD: configure the actual Back origin.');
        }
        if ($runtimeUser === 'root' || preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $runtimeUser) !== 1) {
            throw new \RuntimeException('Backend CD: invalid non-root PHP account.');
        }
        return ['DEPLOY_PATH' => $path, 'HEALTH_URL' => $origin.'/api/health', 'RUNTIME_USER' => $runtimeUser];
    }

    /** @return array{0: string, 1: string} */
    public function repositoryFromOrigin(string $origin): array
    {
        if (preg_match('~^(?:https://github\.com/|git@github\.com:|ssh://git@github\.com/)([A-Za-z0-9-]+)/([A-Za-z0-9_.-]+)/?$~D', trim($origin), $match) !== 1) {
            throw new \RuntimeException('Backend CD: origin must identify a GitHub project repository.');
        }
        $name = preg_replace('/\.git$/D', '', $match[2]);
        if ($name === '' || $name === '.' || $name === '..') {
            throw new \RuntimeException('Backend CD: invalid project repository.');
        }
        return [$match[1], $name];
    }

    /** Derive values exclusively from the deployed checkout, environment and current PHP UID. */
    public function configure(string $backend, string $pat): string
    {
        if (trim($pat) === '') {
            return 'Backend CD not configured automatically: configure the repository variables manually.';
        }
        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')
            || ($uid = posix_geteuid()) <= 0 || !is_array($account = posix_getpwuid($uid))) {
            throw new \RuntimeException('Backend CD: unable to identify the non-root PHP account.');
        }
        $values = $this->values($backend, $this->configuredOrigin($backend), (string) ($account['name'] ?? ''));
        $this->publish($this->configuredRepository($backend), $values, $pat);
        return 'Backend CD configuration saved on GitHub (deployment not triggered).';
    }

    private function configuredOrigin(string $backend): string
    {
        $file = $backend.'/.env.local';
        if (is_link($file) || !is_file($file)) {
            throw new \RuntimeException('Backend CD: production environment unavailable.');
        }
        try {
            $contents = file_get_contents($file);
            $env = (new Dotenv())->parse($contents === false ? '' : $contents);
        } catch (\Throwable) {
            throw new \RuntimeException('Backend CD: production environment unavailable.');
        }
        return (string) ($env['SYMSVEL_BACK_ORIGIN'] ?? '');
    }

    private function configuredRepository(string $backend): array
    {
        // Read the local Git config without includes or a Git safe-directory override.
        // The FPM account need not own the checkout or execute its Git hooks.
        $git = $backend.'/.git';
        if (is_link($git) || !is_dir($git) || is_link($git.'/config') || !is_file($git.'/config')) {
            throw new \RuntimeException('Backend CD: project Git checkout unavailable.');
        }
        try {
            $process = new Process(['git', 'config', '--file', $git.'/config', '--no-includes', '--get', 'remote.origin.url']);
            $process->setTimeout(5);
            $process->mustRun();
            $remote = trim($process->getOutput());
        } catch (\Throwable) {
            throw new \RuntimeException('Backend CD: unable to read the project Git origin.');
        }
        return $this->repositoryFromOrigin($remote);
    }

    /** Publish only confirmed static targets, before dispatching any workflow. */
    public function configureInterfaces(string $backend, array $repositories, array $paths, string $pat): array
    {
        $config = new ProductionSetupConfig();
        $paths = $config->deploymentPaths($backend, $repositories, $paths, true);
        if ($paths === []) {
            return [];
        }
        $configuredOrigin = $this->configuredOrigin($backend);
        $origin = (new ProjectUrlMapping())->normalize(['back' => $configuredOrigin, 'bo' => $configuredOrigin], true)['back'];
        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        if (preg_match('~(?:^|\.)(?:example\.(?:com|net|org)|example|localhost)$~D', $host) === 1) {
            throw new \RuntimeException('Interface CD: configure the actual Back origin.');
        }
        $backendRepo = array_map('strtolower', $this->configuredRepository($backend));
        $targets = [];
        foreach ($paths as $scope => $path) {
            $repo = $this->repositoryFromOrigin($repositories[$scope]);
            if (array_map('strtolower', $repo) === $backendRepo) {
                throw new \RuntimeException('Interface CD: an interface cannot use the Backend repository.');
            }
            $targets[$scope] = [$repo, ['PUBLIC_API_URL' => $origin, 'DEPLOY_PATH' => $path]];
        }
        $messages = [];
        foreach ($targets as $scope => [$repo, $values]) {
            $this->publish($repo, $values, $pat);
            $messages[] = strtoupper($scope).' CD configuration saved on GitHub.';
        }
        return $messages;
    }

    /** @param array{0: string, 1: string} $repository
     * @param array{DEPLOY_PATH: string, HEALTH_URL: string, RUNTIME_USER: string}|array{PUBLIC_API_URL: string, DEPLOY_PATH: string} $values
     */
    public function publish(array $repository, array $values, string $pat): void
    {
        // Validate the repository again at the API boundary.
        if (count($repository) !== 2 || !is_string($repository[0] ?? null) || !is_string($repository[1] ?? null)
            || preg_match('/^[A-Za-z0-9-]+$/D', $repository[0]) !== 1
            || preg_match('/^[A-Za-z0-9_.-]+$/D', $repository[1]) !== 1
            || in_array($repository[1], ['.', '..'], true) || trim($pat) === ''
            || !in_array(array_keys($values), [['DEPLOY_PATH', 'HEALTH_URL', 'RUNTIME_USER'], ['PUBLIC_API_URL', 'DEPLOY_PATH']], true)) {
            throw new \RuntimeException('Backend CD: invalid publication parameters.');
        }
        $url = sprintf('https://api.github.com/repos/%s/%s/actions/variables', ...$repository);
        $client = $this->client ?? HttpClient::create(['timeout' => 15]);
        $options = [
            'headers' => [
                'Authorization' => 'Bearer '.trim($pat),
                'Accept' => 'application/vnd.github+json',
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'max_redirects' => 0,
        ];
        $missing = [];
        // Check every variable before writing any. Do not silently overwrite an
        // existing target: one repository may already deploy to another host.
        foreach ($values as $name => $value) {
            try {
                $response = $client->request('GET', $url.'/'.$name, $options);
                $status = $response->getStatusCode();
                $current = $status === 200 ? $response->toArray(false) : [];
            } catch (\Throwable) {
                throw new \RuntimeException('GitHub CD: unable to read GitHub variable '.$name.'.');
            }
            if ($status === 404) {
                $missing[$name] = $value;
            } elseif ($status !== 200) {
                throw new \RuntimeException('GitHub CD: GitHub rejected variable '.$name.' (HTTP '.$status.'). Setup remains open for retry.');
            } elseif (($current['value'] ?? null) !== $value) {
                throw new \RuntimeException('GitHub CD: existing variable '.$name.' differs. Confirm the deployment target in GitHub before retrying Setup.');
            }
        }
        foreach ($missing as $name => $value) {
            try {
                $status = $client->request('POST', $url, $options + ['json' => ['name' => $name, 'value' => $value]])->getStatusCode();
            } catch (\Throwable) {
                throw new \RuntimeException('GitHub CD: unable to publish GitHub variable '.$name.'. Setup remains open for retry.');
            }
            if ($status !== 201) {
                throw new \RuntimeException('GitHub CD: GitHub rejected variable '.$name.' (HTTP '.$status.'). Setup remains open for retry.');
            }
        }
    }
}
