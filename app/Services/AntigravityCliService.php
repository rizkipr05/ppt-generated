<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class AntigravityCliService
{
    public function resolveBinary(): ?string
    {
        $configured = trim((string) config('ai_soap.antigravity.binary', ''));
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        $home = $this->resolveUnixHomeDirectory();

        $candidates = array_filter([
            $home !== '' ? $home.DIRECTORY_SEPARATOR.'.local'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'agy' : null,
            $home !== '' ? $home.DIRECTORY_SEPARATOR.'.agy'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'agy' : null,
            '/usr/local/bin/agy',
            '/usr/bin/agy',
            getenv('LOCALAPPDATA') ? getenv('LOCALAPPDATA').DIRECTORY_SEPARATOR.'agy'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'agy.exe' : null,
            getenv('USERPROFILE') ? getenv('USERPROFILE').DIRECTORY_SEPARATOR.'AppData'.DIRECTORY_SEPARATOR.'Local'.DIRECTORY_SEPARATOR.'agy'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'agy.exe' : null,
            'C:\\Users\\User\\AppData\\Local\\agy\\bin\\agy.exe',
        ]);

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return $this->findOnPath();
    }

    public function isAvailable(): bool
    {
        return $this->resolveBinary() !== null;
    }

    public function prompt(
        string $prompt,
        ?string $model = null,
        ?string $addReadDir = null,
        int $timeoutSeconds = 120
    ): array {
        @set_time_limit(max(180, $timeoutSeconds + 30));

        $binary = $this->resolveBinary();
        if (! $binary) {
            throw new \RuntimeException('Antigravity CLI (agy) tidak ditemukan pada sistem ini.');
        }

        $startedAt = microtime(true);

        $args = [
            $binary,
            '--output-format',
            'text',
            '--disable-slash-commands',
            '--print-timeout',
            "{$timeoutSeconds}s",
        ];

        $trimmedModel = trim((string) $model);
        if ($trimmedModel !== '' && ! in_array(strtolower($trimmedModel), ['default', 'gpt-4o-mini'], true)) {
            $args[] = '--model='.$trimmedModel;
        }

        if ($addReadDir !== null && $addReadDir !== '' && is_dir($addReadDir)) {
            $args[] = '--add-dir';
            $args[] = $addReadDir;
        }

        $args[] = '--print='.$prompt;

        $env = $this->buildProcessEnv($binary);

        $process = new Process($args, base_path(), $env);
        $process->setTimeout($timeoutSeconds + 15);
        $process->run();

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
        $output = trim($process->getOutput());
        $errorOutput = trim($process->getErrorOutput());

        if (! $process->isSuccessful()) {
            $detail = $errorOutput !== '' ? $errorOutput : $output;
            Log::error('Antigravity CLI failed', [
                'exit_code' => $process->getExitCode(),
                'stderr' => $errorOutput,
                'stdout' => $output,
            ]);

            throw new \RuntimeException('Antigravity AI gagal dieksekusi: '.$this->summarizeCliError($detail, $process->getExitCode()));
        }

        if ($output === '') {
            throw new \RuntimeException('Antigravity AI mengembalikan respons kosong.');
        }

        return [
            'output' => $output,
            'duration_ms' => $durationMs,
            'binary' => $binary,
        ];
    }

    public function buildProcessEnv(?string $binary = null): array
    {
        $env = [];

        $rawEnv = getenv();
        if (is_array($rawEnv)) {
            foreach ($rawEnv as $k => $v) {
                if (is_string($k) && $v !== false && $v !== '') {
                    $env[$k] = (string) $v;
                }
            }
        }

        foreach (array_merge($_SERVER, $_ENV) as $k => $v) {
            if (is_string($k) && is_scalar($v) && (string) $v !== '' && ! isset($env[$k])) {
                $env[$k] = (string) $v;
            }
        }

        $criticalKeys = [
            'USERPROFILE',
            'LOCALAPPDATA',
            'APPDATA',
            'HOMEDRIVE',
            'HOMEPATH',
            'HOME',
            'SystemRoot',
            'SystemDrive',
            'WINDIR',
            'TEMP',
            'TMP',
            'PATH',
            'Path',
            'PATHEXT',
            'COMSPEC',
            'ProgramData',
            'USERNAME',
        ];

        foreach ($criticalKeys as $key) {
            if (! isset($env[$key]) || $env[$key] === '') {
                $val = getenv($key);
                if ($val !== false && $val !== '') {
                    $env[$key] = (string) $val;
                }
            }
        }

        $normalizedBinary = $binary !== null ? str_replace('/', '\\', $binary) : '';
        $isWindowsBinary = $normalizedBinary !== '' && preg_match('/^[A-Za-z]:\\\\/', $normalizedBinary) === 1;

        if (PHP_OS_FAMILY === 'Windows' || $isWindowsBinary) {
            $userProfile = $env['USERPROFILE'] ?? '';
            if ($userProfile === '' && $normalizedBinary !== '') {
                if (preg_match('/^(.+?)\\\\AppData\\\\Local\\\\agy\\\\bin\\\\agy\.exe$/i', $normalizedBinary, $m)) {
                    $userProfile = $m[1];
                }
            }
            if ($userProfile === '' && is_dir('C:\\Users\\User')) {
                $userProfile = 'C:\\Users\\User';
            }

            if ($userProfile !== '') {
                $env['USERPROFILE'] = $userProfile;
                $env['HOME'] = $env['HOME'] ?? $userProfile;
                $env['LOCALAPPDATA'] = $env['LOCALAPPDATA'] ?? ($userProfile.'\\AppData\\Local');
                $env['APPDATA'] = $env['APPDATA'] ?? ($userProfile.'\\AppData\\Roaming');
                $env['TEMP'] = $env['TEMP'] ?? ($userProfile.'\\AppData\\Local\\Temp');
                $env['TMP'] = $env['TMP'] ?? $env['TEMP'];

                if (strlen($userProfile) >= 3 && $userProfile[1] === ':') {
                    $env['HOMEDRIVE'] = $env['HOMEDRIVE'] ?? substr($userProfile, 0, 2);
                    $env['HOMEPATH'] = $env['HOMEPATH'] ?? substr($userProfile, 2);
                }
            }

            $env['SystemRoot'] = $env['SystemRoot'] ?? ($env['WINDIR'] ?? 'C:\\Windows');
            $env['WINDIR'] = $env['WINDIR'] ?? $env['SystemRoot'];
            $env['SystemDrive'] = $env['SystemDrive'] ?? 'C:';

            if (! isset($env['PATH']) && isset($env['Path'])) {
                $env['PATH'] = $env['Path'];
            }
            if (! isset($env['PATH']) || $env['PATH'] === '') {
                $env['PATH'] = 'C:\\Windows\\system32;C:\\Windows';
            }
        } else {
            $unixHome = $env['HOME'] ?? '';
            if ($unixHome === '' && $binary !== null && preg_match('#^((?:/home|/Users)/[^/]+)/#', $binary, $m)) {
                $unixHome = $m[1];
            }
            if ($unixHome === '') {
                $unixHome = $this->resolveUnixHomeDirectory();
            }

            if ($unixHome !== '') {
                $env['HOME'] = $unixHome;
                $env['XDG_CONFIG_HOME'] = $env['XDG_CONFIG_HOME'] ?? ($unixHome.'/.config');
                $env['XDG_CACHE_HOME'] = $env['XDG_CACHE_HOME'] ?? ($unixHome.'/.cache');
            }

            $env['TMPDIR'] = $env['TMPDIR'] ?? sys_get_temp_dir();

            $extraPaths = array_filter([
                $unixHome !== '' ? $unixHome.'/.local/bin' : null,
                '/usr/local/bin',
                '/usr/bin',
                '/bin',
            ]);
            $currentPath = $env['PATH'] ?? '';
            $mergedPaths = array_values(array_unique(array_filter(array_merge(
                $extraPaths,
                explode(PATH_SEPARATOR, $currentPath)
            ))));
            $env['PATH'] = implode(PATH_SEPARATOR, $mergedPaths);
        }

        return $env;
    }

    protected function resolveUnixHomeDirectory(): string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return '';
        }

        $home = trim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? ($_ENV['HOME'] ?? ''))));
        if ($home !== '' && is_dir($home)) {
            return rtrim($home, '/');
        }

        if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
            $pw = @posix_getpwuid(posix_geteuid());
            if (is_array($pw) && ! empty($pw['dir']) && is_dir($pw['dir'])) {
                return rtrim((string) $pw['dir'], '/');
            }
        }

        return '';
    }

    protected function summarizeCliError(string $detail, ?int $exitCode): string
    {
        if ($detail === '') {
            return 'exit code '.(string) $exitCode;
        }

        // Potong stack trace Go yang panjang agar pesan di UI tetap ringkas dan terbaca
        $cutPos = strpos($detail, '(1) attached stack trace');
        if ($cutPos !== false) {
            $detail = trim(substr($detail, 0, $cutPos));
        }

        if (mb_strlen($detail) > 360) {
            $detail = mb_substr($detail, 0, 360).'... (detail lengkap tercatat di storage/logs/laravel.log)';
        }

        return $detail;
    }

    protected function findOnPath(): ?string
    {
        $cmd = PHP_OS_FAMILY === 'Windows' ? ['where.exe', 'agy'] : ['which', 'agy'];
        $process = new Process($cmd, base_path(), $this->buildProcessEnv());
        $process->setTimeout(5);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $firstLine = trim(strtok($process->getOutput(), "\r\n") ?: '');

        return $firstLine !== '' && is_file($firstLine) ? $firstLine : null;
    }
}
