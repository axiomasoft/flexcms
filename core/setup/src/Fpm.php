<?php

declare(strict_types=1);

namespace Flex\Setup;

use Flex\Trust\Clients\Data\InstallLocation;
use Flex\Trust\Clients\PrivateState;
use Illuminate\Contracts\Events\Dispatcher;
use Symfony\Component\Process\Process;

/** Dedicated, non-public FPM pool. Only the local installer can open this socket. */
final class Fpm
{
    /** @var array<string, string> */
    private array $cookies = [];

    private function __construct(private readonly string $socket, private readonly string $root, private readonly string $domain, private readonly ?Dispatcher $events = null) {}

    /**
     * @template T
     *
     * @param  \Closure(self): T  $probe
     * @return T
     */
    public static function run(InstallPlan $plan, string $root, Dispatcher $events, \Closure $probe): mixed
    {
        return self::pool($plan->intent->location->privateDir, $root, $plan->intent->receipt->domain, $events, $probe);
    }

    /**
     * @template T
     *
     * @param  \Closure(self): T  $probe
     * @return T
     */
    public static function current(InstallLocation $location, Dispatcher $events, \Closure $probe): mixed
    {
        $dir = $location->privateDir;
        $host = json_decode(InstallIntent::file($dir.'/host.json'), true, flags: JSON_THROW_ON_ERROR);
        $tree = is_array($host) && is_string($host['tree'] ?? null) ? $host['tree'] : '';
        $domain = is_array($host) && is_string($host['domain'] ?? null) ? $host['domain'] : '';
        InstallFailure::check($tree !== '' && realpath($location->currentLink) === $tree
            && str_starts_with($tree, $location->stagingDir.'/'), 'current_mismatch');

        return self::pool($dir, $location->currentLink, $domain, $events, $probe);
    }

    /**
     * Observe the serving pool without starting or reloading a process.
     *
     * @param  array<string, mixed>  $host
     */
    public static function live(string $private, array $host): self
    {
        $socket = $private.'/fpm.sock';
        InstallFailure::check(realpath($socket) === $socket && filetype($socket) === 'socket'
            && (fileperms($socket) & 0777) === 0600 && fileowner($socket) === posix_geteuid(), 'live_socket');
        $tree = is_string($host['tree'] ?? null) ? $host['tree'] : '';
        $domain = is_string($host['domain'] ?? null) ? $host['domain'] : '';

        return new self($socket, $tree, $domain);
    }

    public static function binary(): ?string
    {
        $pathEnv = getenv('PATH');
        $dirs = is_string($pathEnv) && $pathEnv !== '' ? explode(PATH_SEPARATOR, $pathEnv) : [];
        foreach ($dirs as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/').'/php-fpm';
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        foreach (['/usr/local/sbin/php-fpm', '/usr/sbin/php-fpm'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function isAvailable(): bool
    {
        return self::binary() !== null;
    }

    /**
     * @template T
     *
     * @param  \Closure(self): T  $probe
     * @return T
     */
    private static function pool(string $dir, string $root, string $domain, Dispatcher $events, \Closure $probe): mixed
    {
        $binary = self::binary();
        InstallFailure::check($binary !== null, 'fpm_unavailable');
        $socket = $dir.'/probe.sock';
        $config = "$dir/probe.conf";
        InstallFailure::check(strlen($socket) < 104 && strpbrk($dir, "\n\r;[]\"$") === false && ! is_link($config), 'probe_path');
        $pool = "[global]\nerror_log = /proc/self/fd/2\n[closed]\nlisten = \"$socket\"\nlisten.mode = 0600\n"
            ."pm = static\npm.max_children = 1\nclear_env = yes\nenv[FLEXCMS_CLOSED_POOL] = \$FLEXCMS_CLOSED_POOL\nphp_admin_value[memory_limit] = 512M\n";
        (new PrivateState)->atomicWriteAndVerify($config, $pool, 0600);
        $process = new Process([$binary, '-F', '-y', $config], $root,
            ['FLEXCMS_CLOSED_POOL' => $dir, 'FLEXCMS_LOCK_TOKEN' => false, 'SITES_INSTALLER_ID' => false]);
        $process->start();
        try {
            for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
                if (file_exists($socket)) {
                    return $probe(new self($socket, $root, $domain, $events));
                }
                usleep(20000);
            }
            throw new InstallFailure('fpm_unavailable');
        } finally {
            $process->stop(1);
        }
    }

    private function frame(int $type, string $data): string
    {
        return pack('CCnnCC', 1, $type, 1, strlen($data), 0, 0).$data;
    }

    private function length(string $value): string
    {
        return strlen($value) < 128 ? chr(strlen($value)) : pack('N', strlen($value) | 0x80000000);
    }

    /**
     * @param  array<string, scalar>  $fields
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    public function request(string $path, #[\SensitiveParameter] array $fields = [], ?string $host = null): array
    {
        $body = http_build_query($fields);
        $params = ['SCRIPT_FILENAME' => $this->root.'/public/index.php', 'DOCUMENT_ROOT' => $this->root.'/public',
            'SCRIPT_NAME' => '/index.php', 'REQUEST_URI' => $path, 'QUERY_STRING' => (string) parse_url($path, PHP_URL_QUERY), 'SERVER_PROTOCOL' => 'HTTP/1.1', 'HTTPS' => 'on',
            'REQUEST_METHOD' => $fields !== [] ? 'POST' : 'GET', 'SERVER_PORT' => '443', 'SERVER_NAME' => $this->domain,
            'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => $host ?? $this->domain, 'CONTENT_LENGTH' => (string) strlen($body),
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_COOKIE' => implode('; ', $this->cookies)];
        if ($path === '/_deployment') {
            $params['FLEXCMS_LOCAL_PROBE'] = '1';
        }
        $input = '';
        foreach ($params as $key => $value) {
            $input .= $this->length($key).$this->length($value).$key.$value;
        }
        $wire = $this->frame(1, pack('nCxxxxx', 1, 0)).$this->frame(4, $input).$this->frame(4, '')
            .($body === '' ? '' : $this->frame(5, $body)).$this->frame(5, '');
        $socket = @stream_socket_client('unix://'.$this->socket, $errno, $error, 3);
        if ($socket === false) {
            throw new InstallFailure('fpm_socket');
        }
        try {
            stream_set_timeout($socket, 8);
            InstallFailure::check(fwrite($socket, $wire) === strlen($wire), 'fpm_send');
            $response = '';
            do {
                $header = stream_get_contents($socket, 8);
                if (! is_string($header) || strlen($header) !== 8) {
                    throw new InstallFailure('fpm_header');
                }
                $record = unpack('Cversion/Ctype/nid/nsize/Cpadding/Creserved', $header);
                if (! is_array($record)) {
                    throw new InstallFailure('fpm_header');
                }
                $size = is_int($record['size'] ?? null) ? $record['size'] : 0;
                $padding = is_int($record['padding'] ?? null) ? $record['padding'] : 0;
                $type = is_int($record['type'] ?? null) ? $record['type'] : 0;
                $data = stream_get_contents($socket, $size + $padding);
                if (! is_string($data)) {
                    throw new InstallFailure('fpm_header');
                }
                if ($type === 6) {
                    $response .= substr($data, 0, $size);
                }
            } while ($type !== 3);
        } finally {
            fclose($socket);
        }
        InstallFailure::check(str_contains($response, "\r\n\r\n"), 'fpm_response');
        [$raw, $html] = explode("\r\n\r\n", $response, 2);
        $headers = [];
        foreach (explode("\r\n", $raw) as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
            if (strtolower($name) === 'set-cookie') {
                $this->cookies[explode('=', $value, 2)[0]] = explode(';', $value, 2)[0];
            }
        }
        $status = (int) ($headers['status'] ?? 200);
        $this->events?->dispatch('installation.http', [$params['REQUEST_METHOD'], 'https://'.$params['HTTP_HOST'].$path, $status, $html]);

        return [$status, $html, $headers];
    }
}
