<?php

declare(strict_types=1);

use Modules\Announcement\Mcp\Tools\AnnouncementManageTool;

it('declares valid MCP metadata in module.json and optional laravel/mcp suggest in composer.json', function (): void {
    $root = dirname(__DIR__, 2);
    $manifest = json_decode((string) file_get_contents($root.'/module.json'), true, 512, JSON_THROW_ON_ERROR);
    $composer = json_decode((string) file_get_contents($root.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($composer['require']['laravel/mcp'] ?? null)->toBeNull()
        ->and($composer['suggest']['laravel/mcp'] ?? null)->toBe('^1.0')
        ->and($manifest['mcp']['prefix'] ?? null)->toBe('announcement')
        ->and($manifest['mcp']['enabled_by_default'] ?? null)->toBeTrue()
        ->and($manifest['mcp']['skills'] ?? [])->toContain('resources/mcp/skills')
        ->and($manifest['mcp']['instructions'] ?? '')->not->toBeEmpty();
});

it('ships properly prefixed MCP tools, resources, prompts, and skills', function (): void {
    $root = dirname(__DIR__, 2);

    $tools = glob($root.'/app/Mcp/Tools/*.php') ?: [];
    expect($tools)->toHaveCount(2);
    foreach ($tools as $file) {
        $src = (string) file_get_contents($file);
        expect($src)->toMatch("/#\[Name\('announcement-[a-z0-9-]+'\)\]/")
            ->and($src)->toContain('AuthorizesModuleMcpRequests');
    }

    $resources = glob($root.'/app/Mcp/Resources/*.php') ?: [];
    expect($resources)->toHaveCount(1);
    expect((string) file_get_contents($resources[0]))->toContain("#[Uri('module://announcement/active-feed')]");

    $prompts = glob($root.'/app/Mcp/Prompts/*.php') ?: [];
    expect($prompts)->toHaveCount(1);
    expect((string) file_get_contents($prompts[0]))->toMatch("/#\[Name\('announcement-[a-z0-9-]+'\)\]/");

    expect(is_file($root.'/resources/mcp/skills/announcement-communications/SKILL.md'))->toBeTrue();
});

it('enforces safe URL validation on announcement links when host MCP SDK is loaded', function (): void {
    if (! class_exists(Laravel\Mcp\Server\Tool::class)) {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/app/Mcp/Tools/AnnouncementManageTool.php');
        expect($src)->toContain('function isSafeLink')
            ->and($src)->toContain("in_array(\$scheme, ['http', 'https'], true)");

        return;
    }

    expect(AnnouncementManageTool::isSafeLink('https://school.example.edu/circular'))->toBeTrue()
        ->and(AnnouncementManageTool::isSafeLink('/students/announcements'))->toBeTrue()
        ->and(AnnouncementManageTool::isSafeLink(''))->toBeTrue()
        ->and(AnnouncementManageTool::isSafeLink('javascript:alert(1)'))->toBeFalse()
        ->and(AnnouncementManageTool::isSafeLink('//evil.example.com/phish'))->toBeFalse()
        ->and(AnnouncementManageTool::isSafeLink('data:text/html,hi'))->toBeFalse();
});
