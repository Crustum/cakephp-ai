<?php
declare(strict_types=1);

use Cake\Core\Configure;
use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Mcp\CakedcMcpBridge;
use Crustum\Ai\Mcp\Mcp;
use Crustum\Ai\Tools\CakedcMcpTool;
use Crustum\Ai\Tools\Request;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\Tool as SdkTool;

beforeEach(function (): void {
    if (!class_exists(SdkTool::class)) {
        $this->markTestSkipped('cakedc/cakephp-mcp has no Cake 6 port yet.');
    }

    Configure::write('Ai.mcp.driver', 'cakedc/cakephp-mcp');
});

afterEach(function (): void {
    Configure::write('Ai.mcp.driver', 'crustum/mcp');
});

test('it identifies as the cakedc bridge when installed', function (): void {
    $bridge = new CakedcMcpBridge();

    expect($bridge->name())->toBe('cakedc/cakephp-mcp')
        ->and($bridge->isAvailable())->toBeTrue();
});

test('it supports sdk tools and wrappers only', function (): void {
    $bridge = new CakedcMcpBridge();
    $sdkTool = new SdkTool('echo', null, ['type' => 'object'], null, null);

    expect($bridge->supports($sdkTool))->toBeTrue()
        ->and($bridge->supports(new stdClass()))->toBeFalse();
});

test('it passes wrappers through', function (): void {
    $bridge = new CakedcMcpBridge();
    $wrapped = new CakedcMcpTool(
        new SdkTool('echo', null, ['type' => 'object'], null, null),
        fn(array $arguments): CallToolResult => new CallToolResult([new TextContent('ok')]),
    );

    expect($bridge->supports($wrapped))->toBeTrue()
        ->and($bridge->wrap($wrapped))->toBe($wrapped);
});

test('it refuses bare sdk tools without a client binding', function (): void {
    $bridge = new CakedcMcpBridge();
    $sdkTool = new SdkTool('echo', null, ['type' => 'object'], null, null);

    expect(fn(): Tool => $bridge->wrap($sdkTool))->toThrow(LogicException::class);
});

test('it resolves through the registry when enabled', function (): void {
    $sdkTool = new SdkTool('echo', null, ['type' => 'object'], null, null);

    expect(Mcp::bridge())->toBeInstanceOf(CakedcMcpBridge::class)
        ->and(Mcp::supports($sdkTool))->toBeTrue();
});

test('it stays inert when disabled', function (): void {
    Configure::write('Ai.mcp.driver', 'disabled');

    $sdkTool = new SdkTool('echo', null, ['type' => 'object'], null, null);

    expect(Mcp::bridge())->toBeNull()
        ->and(Mcp::supports($sdkTool))->toBeFalse()
        ->and(fn(): Tool => Mcp::wrap($sdkTool))->toThrow(LogicException::class);
});

test('it fails unknown clients without sending anything', function (): void {
    $bridge = new CakedcMcpBridge();

    expect(fn(): array => $bridge->tools('missing-client'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $bridge->close('missing-client'))->toThrow(InvalidArgumentException::class);
});

test('it executes wrapped tools through the bound caller', function (): void {
    $tool = new CakedcMcpTool(
        new SdkTool('echo', null, ['type' => 'object'], null, null),
        fn(array $arguments): CallToolResult => new CallToolResult([new TextContent((string)($arguments['text'] ?? ''))]),
    );

    expect($tool->handle(new Request(['text' => 'hi'])))->toBe('hi');
});
