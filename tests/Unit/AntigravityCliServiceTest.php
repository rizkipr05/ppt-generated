<?php

namespace Tests\Unit;

use App\Services\AntigravityCliService;
use Tests\TestCase;

class AntigravityCliServiceTest extends TestCase
{
    public function test_build_process_env_populates_windows_userprofile_even_when_superglobals_empty(): void
    {
        $originalEnv = $_ENV;
        $originalServer = $_SERVER;

        try {
            $_ENV = [];
            $_SERVER = [];

            /** @var AntigravityCliService $cli */
            $cli = app(AntigravityCliService::class);
            $env = $cli->buildProcessEnv('C:\\Users\\DemoUser\\AppData\\Local\\agy\\bin\\agy.exe');

            $this->assertNotEmpty($env['USERPROFILE'] ?? '');
            $this->assertNotEmpty($env['LOCALAPPDATA'] ?? '');
            $this->assertNotEmpty($env['APPDATA'] ?? '');
            $this->assertNotEmpty($env['TEMP'] ?? '');
            $this->assertNotEmpty($env['PATH'] ?? '');
        } finally {
            $_ENV = $originalEnv;
            $_SERVER = $originalServer;
        }
    }

    public function test_build_process_env_populates_unix_home_and_local_bin_path(): void
    {
        /** @var AntigravityCliService $cli */
        $cli = app(AntigravityCliService::class);
        $env = $cli->buildProcessEnv('/home/demo/.local/bin/agy');

        $this->assertNotEmpty($env['HOME'] ?? '');
        $this->assertStringContainsString('.local/bin', $env['PATH'] ?? '');
    }
}
