<?php

use App\Http\Controllers\Api\Admin\WorkDailyLogController;

uses(Tests\TestCase::class);

function workDailyReportModelCatalog(): array
{
    $controller = app(WorkDailyLogController::class);
    $method = new ReflectionMethod($controller, 'fetchOpenClawModels');
    $method->setAccessible(true);

    return $method->invoke($controller, 'github-copilot/gpt-5.2-codex');
}

it('报表模型列表提供已配置的本机 CLI 模型', function () {
    config([
        'services.openclaw.gateway_url' => null,
        'services.local_claude.bridge_url' => 'http://claude-bridge.test',
    ]);

    expect(workDailyReportModelCatalog())->toContain(
        'local-codex/gpt-6-sol',
        'local-codex/gpt-6-astra',
        'local-agy/gemini-4-argon-high',
        'local-claude/claude-opus-4-6',
        'local-claude/claude-opus-4-8',
        'local-claude/claude-opus-5',
        'local-claude/claude-opus-5-5',
    );
});

it('报表模型列表不再提供已下线的 Codex 旧版本', function () {
    // gpt-5.5 已移除，gpt-5.6 sol/terra 已被 gpt-6 系列替代；gpt-6-terra 本机 ChatGPT 账号不支持，不能出现
    config(['services.openclaw.gateway_url' => null]);

    expect(workDailyReportModelCatalog())
        ->not->toContain('local-codex/gpt-5.5')
        ->not->toContain('local-codex/gpt-5.6-sol')
        ->not->toContain('local-codex/gpt-5.6-terra')
        ->not->toContain('local-codex/gpt-6-terra');
});

it('报表模型列表不再暴露走 CLI 默认模型的通用入口', function () {
    // 通用入口指向的就是 CLI 当前默认模型，与具体版本项重复且看不出选中的是哪个
    config(['services.openclaw.gateway_url' => null]);

    expect(workDailyReportModelCatalog())
        ->not->toContain('local-codex/codex-cli')
        ->not->toContain('local-agy/agy-cli')
        ->not->toContain('local-claude/claude-cli');
});

it('未配置 Claude 桥接时隐藏本机 Claude 模型', function () {
    config([
        'services.openclaw.gateway_url' => null,
        'services.local_claude.bridge_url' => null,
    ]);

    $models = workDailyReportModelCatalog();

    expect($models)->toContain('local-codex/gpt-6-sol', 'local-agy/gemini-4-argon-high');
    expect(array_filter($models, fn ($model) => str_starts_with($model, 'local-claude/')))->toBe([]);
});
