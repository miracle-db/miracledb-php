<?php

declare(strict_types=1);

namespace MiracleDB\Tests;

/**
 * Lance un binaire `miracledb serve` en sous-processus pour les tests E2E,
 * sur un port éphémère, avec un WAL temporaire et un schéma de tests.
 *
 * Les tests qui ont besoin d'un serveur réel utilisent ce helper. S'il ne
 * trouve pas le binaire compilé, les tests sont marqués SKIPPED pour éviter
 * d'échouer en CI sans Rust toolchain.
 */
final class ServerHandle
{
    /** @var resource|null */
    private $process;
    /** @var array<int, resource> */
    private array $pipes = [];
    public readonly string $host;
    public readonly int $port;
    public readonly string $walPath;
    public readonly string $schemaPath;

    public function __construct(int $port, string $walPath, string $schemaPath)
    {
        $this->host = '127.0.0.1';
        $this->port = $port;
        $this->walPath = $walPath;
        $this->schemaPath = $schemaPath;
    }

    public static function findBinary(): ?string
    {
        $configured = getenv('MDB_SERVER_BIN');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $root = dirname(__DIR__, 3);
        foreach (['release', 'debug'] as $profile) {
            $candidate = "$root/target/$profile/miracledb";
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * Démarre le binaire dans un sous-processus et attend que le port soit
     * disponible. Renvoie le PID.
     */
    public function start(string $binary): int
    {
        $cmd = [
            $binary,
            'serve',
            '--port', (string) $this->port,
            '--data', $this->walPath,
            '--schema', $this->schemaPath,
            '--sync-mode', 'always',
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            throw new \RuntimeException('failed to spawn miracledb binary');
        }
        $this->process = $proc;
        $this->pipes = $pipes;
        // Wait for the port to accept connections (up to ~5s).
        for ($i = 0; $i < 50; $i++) {
            usleep(100_000);
            $sock = @fsockopen($this->host, $this->port, $errno, $errstr, 0.5);
            if ($sock !== false) {
                fclose($sock);
                $status = proc_get_status($proc);
                return $status['pid'];
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                $stderr = is_resource($pipes[2]) ? stream_get_contents($pipes[2]) : '(no stderr)';
                throw new \RuntimeException(
                    "miracledb exited before listening: {$stderr}"
                );
            }
        }
        $this->stop();
        throw new \RuntimeException("miracledb did not become ready within timeout");
    }

    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }
        $status = proc_get_status($this->process);
        if ($status['running']) {
            // Le binaire gère Ctrl-C/SIGINT et force un sync WAL avant sortie.
            proc_terminate($this->process, 2);
            // Wait briefly for clean exit, then SIGKILL if needed.
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline) {
                $s = proc_get_status($this->process);
                if (!$s['running']) {
                    break;
                }
                usleep(50_000);
            }
            $s = proc_get_status($this->process);
            if ($s['running']) {
                proc_terminate($this->process, 9);
            }
        }
        foreach ($this->pipes as $p) {
            if (is_resource($p)) {
                fclose($p);
            }
        }
        proc_close($this->process);
        $this->process = null;
        $this->pipes = [];
    }
}
