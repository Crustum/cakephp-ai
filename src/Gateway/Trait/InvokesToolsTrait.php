<?php
declare(strict_types=1);

namespace Crustum\Ai\Gateway\Trait;

use Crustum\Ai\Contracts\Tool;
use Crustum\Ai\Exception\ToolExecutionException;
use Crustum\Ai\Exception\ValidationException;
use Crustum\Ai\Gateway\ParentInvocation;
use Crustum\Ai\Gateway\RunContext;
use Crustum\Ai\Providers\Tools\ToolSearch;
use Crustum\Ai\Tools\Request;
use Crustum\Ai\Tools\Response;
use Crustum\Ai\Tools\ToolNameResolver;
use Crustum\Ai\Utility\Uuid;
use Throwable;

/**
 * Invokes Tools Trait
 *
 * Executes tools and reports their invocations through the run context.
 */
trait InvokesToolsTrait
{
    use MeasuresDurationTrait;

    /**
     * Invoke the given tool with the given arguments.
     *
     * Validation failures are returned to the model so it can correct the
     * arguments and retry. Only the handler itself may fail the tool call,
     * so a listener that throws is never reported as a tool failure.
     *
     * @param \Crustum\Ai\Contracts\Tool $tool Tool to invoke
     * @param array<string, mixed> $arguments Tool arguments
     * @param string|null $toolCallId Stable provider tool-call ID
     * @param \Crustum\Ai\Gateway\RunContext|null $context Run context
     * @return \Crustum\Ai\Tools\Response Tool result text with any client data
     */
    protected function invokeTool(Tool $tool, array $arguments, ?string $toolCallId = null, ?RunContext $context = null): Response
    {
        $toolInvocationId = strtolower(Uuid::v7());

        return ParentInvocation::within($context?->invocationId, $toolInvocationId, function () use ($tool, $arguments, $toolCallId, $toolInvocationId, $context): Response {
            $context?->invokingTool($tool, $arguments, $toolInvocationId);

            $startedAt = hrtime(true);

            try {
                $result = $tool->handle(new Request($arguments, $toolCallId, $toolInvocationId));
            } catch (ValidationException $exception) {
                $result = implode(' ', $exception->messages()) ?: $exception->getMessage();
            } catch (Throwable $throwable) {
                $context?->toolFailed($tool, $arguments, $throwable, $toolInvocationId, $this->elapsedMilliseconds($startedAt));

                throw new ToolExecutionException($throwable);
            }

            $context?->toolInvoked($tool, $arguments, $result, $toolInvocationId, $this->elapsedMilliseconds($startedAt));

            return new Response((string)$result, $result instanceof Response ? $result->data : null);
        });
    }

    /**
     * Find a tool by its name from the given tools array.
     *
     * @param string $name Tool name
     * @param array<int, \Crustum\Ai\Contracts\Tool|\Crustum\Ai\Providers\Tools\ToolSearch> $tools Available tools
     */
    protected function findTool(string $name, array $tools): ?Tool
    {
        foreach ($tools as $tool) {
            if ($tool instanceof ToolSearch) {
                $nested = $this->findTool($name, $tool->tools);

                if ($nested instanceof Tool) {
                    return $nested;
                }

                continue;
            }

            if (ToolNameResolver::resolve($tool) === $name) {
                return $tool;
            }
        }

        return null;
    }
}
