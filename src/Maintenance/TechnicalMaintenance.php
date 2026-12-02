<?php

declare(strict_types=1);

namespace App\Maintenance;

/**
 * Dependency-free HTTP gate. The deployment marker is intentionally independent
 * of the functional maintenance setting stored in the database.
 */
final class TechnicalMaintenance
{
    public const HEADER = 'X-SymSvel-Maintenance';
    public const MODE_HEADER = 'X-SymSvel-Maintenance-Mode';

    /** @var resource|null Retained until PHP finishes the request, including shutdown handlers. */
    private static $requestLock = null;

    /**
     * Hold a shared lock before runtime loading. Recheck the marker after
     * acquisition to close the race between the first check and the lock.
     * Symfony Runtime can include the front controller more than once.
     */
    public static function admit(string $workspace): bool
    {
        if (is_resource(self::$requestLock)) {
            return true;
        }
        if (self::active($workspace)) {
            return false;
        }
        $directory = $workspace.'/.symsvel';
        $path = $directory.'/maintenance-requests.lock';
        if (!is_dir($directory) || is_link($directory) || is_link($path)
            || (file_exists($path) && !is_file($path))) {
            return false;
        }
        // Open an existing inode read-only; only its first creator needs
        // directory write access. Never unlink or truncate this lock file.
        $lock = @fopen($path, 'rb');
        if ($lock === false && !file_exists($path) && !is_link($path)) {
            $lock = @fopen($path, 'x+b');
            if ($lock === false) {
                $lock = @fopen($path, 'rb');
            }
        }
        if ($lock === false) {
            return false;
        }
        if (!flock($lock, LOCK_SH | LOCK_NB) || self::active($workspace)) {
            fclose($lock);
            return false;
        }
        self::$requestLock = $lock;

        return true;
    }

    public static function admitted(): bool
    {
        return is_resource(self::$requestLock);
    }

    public static function active(string $workspace): bool
    {
        $directory = $workspace.'/.symsvel';
        $marker = $directory.'/maintenance.json';
        clearstatcache(true, $directory);
        clearstatcache(true, $marker);

        // Absence of the directory on a new installation is handled by Setup.
        // An unsafe or unreadable existing state must never open the application.
        if (is_link($directory) || (file_exists($directory) && (!is_dir($directory) || !is_readable($directory)))) {
            return true;
        }

        // Even a malformed marker, directory or broken symlink keeps the gate
        // closed. Its owner/revision is validated by the future delivery writer.
        return is_link($marker) || file_exists($marker);
    }

    /**
     * Setup writes these exact origin values as JSON strings in .env.local.
     * Do not interpret arbitrary dotenv expressions, reflect arbitrary origins
     * or trust a regex supplied by an HTTP client.
     *
     * @return list<string>
     */
    public static function allowedOrigins(string $backend): array
    {
        $file = $backend.'/.env.local';
        if (!is_file($file) || is_link($file)) {
            return [];
        }
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }
        $values = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*(SYMSVEL_(?:BO|APP|FRONT)_ORIGIN)\s*=(.*)$/D', $line, $match) !== 1) {
                continue;
            }
            if (array_key_exists($match[1], $values)) {
                return []; // Ambiguous configuration: deny cross-origin access.
            }
            try {
                $origin = json_decode(trim($match[2]), true, 4, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [];
            }
            if (!is_string($origin) || ($origin !== '' && !self::validOrigin($origin))) {
                return [];
            }
            $values[$match[1]] = $origin;
        }

        return array_values(array_unique(array_filter($values, static fn (string $origin): bool => $origin !== '')));
    }

    private static function validOrigin(string $origin): bool
    {
        if (strlen($origin) > 300 || preg_match('~^https?://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin) !== 1) {
            return false;
        }
        $parts = parse_url($origin);
        return is_array($parts) && isset($parts['host'])
            && preg_match('/^(?=.{1,253}$)[a-z0-9]+(?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9]+(?:[a-z0-9-]*[a-z0-9])?)*$/D', $parts['host']) === 1
            && (!isset($parts['port']) || ($parts['port'] >= 1 && $parts['port'] <= 65535));
    }

    /**
     * The CORS contract mirrors the existing native API prefixes, including
     * the two narrow credentialed browser-auth transports.
     *
     * @param array<string, mixed> $server
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public static function response(string $backend, string $path, array $server): array
    {
        $method = (string) ($server['REQUEST_METHOD'] ?? 'GET');
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        $headers = [
            'Cache-Control' => 'no-store',
            'Content-Type' => 'application/json; charset=UTF-8',
            self::HEADER => 'true',
            self::MODE_HEADER => 'technical',
            'Vary' => 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers',
        ];
        $api = preg_match('~^/(?:api|apibo|apiopen)(?:/|$)~D', $path) === 1;
        if ($api && $origin !== '' && in_array($origin, self::allowedOrigins($backend), true)) {
            $browserAuth = preg_match('~^/(?:apibo|apiopen)/auth/browser(?:/|$)~D', $path) === 1;
            $methods = $browserAuth ? ['POST', 'OPTIONS'] : ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
            $allowedHeaders = $browserAuth ? ['content-type'] : ['content-type', 'authorization'];
            $headers['Access-Control-Allow-Origin'] = $origin;
            $headers['Access-Control-Expose-Headers'] = self::HEADER.', '.self::MODE_HEADER;
            if ($browserAuth) {
                $headers['Access-Control-Allow-Credentials'] = 'true';
            }

            // Successful preflights permit the browser to read the subsequent
            // 503. No application request, auth operation or write is executed.
            if ($method === 'OPTIONS') {
                $requestedMethod = (string) ($server['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '');
                $requestedHeaders = array_values(array_filter(array_map(
                    static fn (string $header): string => strtolower(trim($header)),
                    explode(',', (string) ($server['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? '')),
                )));
                if (in_array($requestedMethod, $methods, true) && array_diff($requestedHeaders, $allowedHeaders) === []) {
                    $headers['Access-Control-Allow-Methods'] = implode(', ', $methods);
                    $headers['Access-Control-Allow-Headers'] = implode(', ', $allowedHeaders);
                    unset($headers['Content-Type']);
                    return ['status' => 204, 'headers' => $headers, 'body' => ''];
                }
            }
        }

        return [
            'status' => 503,
            'headers' => $headers,
            'body' => $method === 'HEAD' ? '' : '{"maintenance":true,"maintenance_mode":"technical","error":{"code":"maintenance"}}',
        ];
    }

    /** @param array<string, mixed> $server */
    public static function respond(string $backend, string $path, array $server): never
    {
        $response = self::response($backend, $path, $server);
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header($name.': '.$value);
        }
        echo $response['body'];
        exit;
    }
}
