# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.4.0]

### Added

- Generation runs can enrich their provider once before the first step through `Crustum\Ai\Contracts\RunProviderEnricher` (for example with per-run headers derived from the run context); the loop reuses the enriched instance for every step, other providers pass through unchanged.
- Optional MCP support: MCP is optional and defaults to `auto` — active when its package is installed, off otherwise, so existing installs keep working without config changes. Install either the `crustum/mcp` or the `cakedc/cakephp-mcp` package and select it with the `Ai.mcp.driver` setting (`AI_MCP_DRIVER` env). Without a package the application boots and agents run normally; any explicit MCP use fails with a clear error telling what to install and enable.
- Second MCP stack: agents can use tools from `cakedc/cakephp-mcp` servers through a named `Mcp.clients` entry, with the same tool behavior as the `crustum/mcp` stack (raw server tool names, structured results as JSON, tool errors with the standard prefix). Only app mode is supported: per-user OAuth sign-in, the tool catalog, and in-process hosting of `cakedc` server tools are out of scope.
- Remote audio can be queued for transcription: `Transcription::fromUrl()` builds a transcription from a URL, and `queue()` accepts remote audio (the URL is fetched inside the worker instead of downloading it first); remote files drop their cached fetched response when serialized for the queue.
- The Laravel Cloud provider also generates embeddings (Nova at 1024 dimensions by default, results returned in input order) and answers classification questions through the gateway's Clef endpoint, sending image attachments inline; its default text models moved to `claude-sonnet-5-5` and `claude-haiku-5-5`.

### Changed

- Conversation JSON columns (`attachments`, `steps`, `usage_data`, `meta`) are stored with unescaped Unicode and slashes, so non-ASCII transcript content stays readable instead of `\uXXXX` escapes; existing rows keep decoding unchanged.
- Each delegation to a sub-agent starts its own conversation: `AgentTool` clones the wrapped agent per call, so a remembering sub-agent no longer continues the previous delegation's conversation.

### Fixed

- Store fake assertions match plain provider file IDs (`file_123`, `ProviderDocument('file_456')`) in addition to `fake_file_*` IDs and friendly names, for added and removed files alike.
- The Responses finish reason reports tool calls when any completed `function_call` is present in the output, even when reasoning or message items follow it, instead of losing the tool calls behind the trailing item.

## [2.3.0]

### Added

- Conversation title generation runs as its own agent run through a dedicated `Agents\ConversationTitleAgent` (resolvable/bindable via the container, cheapest model via `#[UseCheapestModel]`), so title runs dispatch their own `AgentPrompted`/`StepCompleted` events with `parentInvocationId` set; a failed title run dispatches `AgentFailed` against the title run and falls back to the prompt text, and a throwing title listener no longer fails the turn. Faked conversations route their titles through the title agent's own fake.
- Gemini Decisions classification: the Gemini provider answers boolean, choice, and score questions (plus image attachments by URI or inline base64) through a new `GeminiClassificationGateway` (`decisions` endpoint, `gemini-decision-1` default), with per-type usage mapping.
- Anthropic code execution containers are reused across the steps of a tool loop (`previous_interaction_id` is not sent); a user-supplied container always wins.
- Stored Gemini interactions continue with `previous_interaction_id` (opt in with the `store` provider option) instead of replaying the full history on every step.
- `InvalidApiKeyException` for missing or invalid API keys: 401 responses (plus Gemini `API_KEY_INVALID` 400s and unregistered-or-leaked 403s, and xAI `Incorrect API key` 400s) now throw with a key hint, via the new `HandlesGeminiErrorsTrait` and `HandlesXaiErrorsTrait`.
- Boolean classification criteria may be arrays: they are sent through `toText()` so arrays arrive as JSON on the OpenAI decisions endpoint.
- Streaming tool input: text-streaming gateways yield `ToolInputStart` / `ToolInputDelta` as a tool call's arguments arrive (Anthropic requests `eager_input_streaming` on streamed function tools); a call cut off by the length limit is withheld from the run and surfaces as `ToolInputError` instead. The Vercel (`tool-input-start/delta/error`) and AG-UI (`TOOL_CALL_START` / `TOOL_CALL_ARGS` / `TOOL_CALL_END` / `TOOL_CALL_RESULT`) protocols carry the streamed input through.
- Mistral and OpenRouter tools marked `#[Strict]` are sent with strict function definitions (`strict: true`) through the shared `supportsStrictTools()` gate (default off, so Groq keeps omitting it).
- Open Responses provider driver (`open-responses`): Responses-API text generation with multi-step tool loops, structured output, streaming (reasoning deltas, tool input events), and attachments whose provider options resolve by provider name. Requests are stateless by default (`store: false`) unless the `store` option opts in, in which case continuations reuse `previous_response_id`.
- Laravel Cloud AI gateway provider (`laravel-cloud`): Claude models are sent unprefixed to the Messages endpoint with Bearer auth and configurable version/beta headers (the meta model still reports the requested catalog id, including on streams); every other model goes to the Open Responses endpoint and always stays stateless. Provider options merge per route with the `laravel-cloud` options winning, and configured URLs normalize to the gateway root.
- Vector store document listing: `Store::documents()` lazily pages through a store's documents (`StoreDocument` with id, source file id, processing status, and metadata); faked stores track added/removed documents and can be seeded.
- Conversation history caching with the `#[CacheMessages]` attribute: Anthropic and OpenRouter stamp an automatic top-level cache breakpoint, Bedrock appends a cache point after the last message on every step. A `1h` messages cache requires the explicit breakpoints to use the same TTL (validated with descriptive errors), and an automatic cache from provider options takes precedence.
- OpenRouter honors the `CacheInstructions` attribute: the system message is sent as a cached block (with TTL support) instead of plain text.
- Audio attachments on the OpenAI-compatible driver: audio maps to `input_audio` parts with the format derived from the MIME type (or sniffed from the content, `finfo` fallback), covering stored, remote, and uploaded audio. Cohere keeps rejecting audio attachments.
- Image masks for OpenAI image edits: a `mask` provider option is sent as the edit mask (rejected without an attached image), and `chatgpt-image` models are handled like the `gpt-image` family.
- Failed steps and stream errors keep the usage the provider reported before the failure (`StepFailed::$usage`, streaming `Error::$usage`).
- Provider tool events carry the `invocation_id` they belong to.
- The run logs a warning naming the provider tools a provider skipped because it does not support them.
- `SimilaritySearch` subclasses can override the search through `search()`; the `using` callback is now optional.

### Changed

- The default OpenAI transcription model is now `gpt-transcribe`, which sends languages as repeated `languages[]` multipart parts instead of a singular `language` field, and rejects diarization (explicit `gpt-4o-transcribe` keeps the old singular `language` behavior).
- Prompted (non-streamed) turns persist the joined text of every completed step as the stored content (structured responses keep their own text).
- Ollama streamed tool calls are appended per chunk instead of merged by position.
- Anthropic tools marked `#[Strict]` are sent with strict `input_schema`s (sanitized) when the provider supports native structured output.
- A sub-agent that throws now fails its tool call with `The tool call failed: ...` instead of ending the run (the sub-agent's own `AgentFailed` is still dispatched); `AgentTool::handle` no longer swallows the error.
- OpenAI (`gpt-image*`) and Azure image moderation is now overridable through the `moderation` provider option (default stays `low`).
- Anthropic web search citations only include sources the answer actually cites (deduplicated across stream and parsed responses).
- Anthropic attachment blocks carry the attachment's provider options (`HasProviderOptions::providerOptions(Lab::Anthropic)` merged first).
- Failed tool results are sent to Anthropic with `is_error: true`.
- The Anthropic tool-definitions cache breakpoint skips deferred (`defer_loading`) tools.
- Anthropic native structured output (`output_config`) honors the agent's tool choice instead of forcing `auto`.
- Replaying an AG-UI tool result keeps the provider call id on both the rebuilt call and the result.
- OpenAI-compatible tool loops replay reasoning under the field the server used (`reasoning` vs `reasoning_content`); the DeepSeek message mapper was collapsed onto the shared mapper with an empty `reasoning_content` default.
- Provider text-model defaults refreshed (Anthropic smartest `claude-fable-5-2`; OpenAI/Azure `gpt-6.2-sol` / `gpt-6.2-astra`; Bedrock cheapest `global.anthropic.claude-haiku-5-5`; Gemini `gemini-4-hydrogen` / `gemini-4-carbon`; OpenRouter `claude-haiku-5.5` / `claude-fable-5.2`), with the matching `config/ai.php` env defaults.
- OpenRouter errors delivered inside a `200` response now throw failover exceptions (`429` → rate-limited, overloaded codes → provider-overloaded) instead of a generic error.
- A provider stream that ends before its finish event now throws instead of returning an incomplete step (all streaming gateways); a later empty Anthropic `message_delta` without a stop reason keeps the earlier one.
- Ollama sends a tool step's thinking back with its tool call, so thinking models see their reasoning within the turn (streamed and parsed).
- Repeated Bedrock document names are numbered in message order (`report`, `report (2)`, case-insensitive) and truncated to 200 characters, since Bedrock rejects duplicates.
- ElevenLabs transcribes remote audio through `source_url` instead of downloading the file; the Laravel Cloud gateway rejects provider file IDs and remote file URLs on both routes.
- Resumed approval tool results are sent in the order the calls were made, so signed follow-ups keep verifying.
- Generated conversation titles are trimmed before shortening.
- Gemini audio that already is WAV is returned unchanged instead of being PCM-wrapped.
- OpenAI-compatible request bodies no longer escape forward slashes, fixing large PDF attachments rejected by OpenRouter.

### Fixed

- Provider stream errors broadcast under the fixed name `error` (the payload `type` still carries the provider code; `stream_failed` keeps its name).
- OpenAI custom `voice_*` voice IDs are sent as `{"id": ...}` objects; built-in voices still pass through unchanged.
- OpenAI-compatible gateways run tool calls sent without an index (inferred from id/name boundaries) or finished with `stop` instead of `tool_calls`; `length`-cut tool calls are still discarded.
- Structured output is decoded from a code fence even when its backticks are unpaired (leading run plus an optional trailing fragment).
- Fake reranking responses that are not rankings now throw instead of being returned as-is.

## [2.2.0]

### Added

- Raw HTTP responses on classification, embeddings, transcription, image, and reranking responses: all five response types expose the provider response through `HasRawResponseTrait`, attached by every gateway (VoyageAi splits `$response`/`$data`; `PendingEmbeddingsGeneration` passes `raw` through, fully-cached generations expose `null`).
- OpenAI billing and quota errors now throw `InsufficientCreditsException`: 402 or 429 responses carrying `insufficient_quota`, `credit_balance_exhausted`, `organization_spend_limit_exceeded`, `project_spend_limit_exceeded`, or `organization_usage_limit_exceeded` are no longer misreported as rate-limited and are excluded from the Retry-After retry (codes list is overridable). See the 1.4 upgrade note.
- `TextDelta::join()` for merged step texts; resumed turns rebuild their content from merged steps (`DatabaseConversationStore`).
- `TextGenerationLoop::pausedForApproval()`: faked agents resume tool approvals when the history is actually paused for approval.
- Tool failure recovery: tool throws are wrapped in the internal `ToolExecutionException`, reported, and returned to the model as failed `ToolResult`s instead of ending the run. Listeners that rethrow still fail the run with the original exception.
- Stored message IDs (`messageId`, `userMessageId`) are now also reported in `RUN_FINISHED` metadata (`AgentUserInteractionProtocol`).

### Fixed

- OpenAI and Azure batch embeddings are returned in input order even when the response is shuffled (`sortBy('index', SORT_ASC)`).
- Credit pattern matching is skipped when the error message is not a string.
- Hosts with a trailing dot are pinned as written in the URL (`Files\UntrustedUrl`).
- Anthropic messages ending with `end_turn` that still hold `tool_use` blocks now run the tool calls.

### Changed

- Anthropic `pause_turn` continuations seed streaming state from the paused replay blocks, and `TextDelta::combine` starts a new paragraph only after a step that ran tools.
- Refreshed Mistral model defaults (`mistral-large-4-0`, `voxtral-mini-tts-3-0`, `voxtral-mini-transcribe-3-0`, plus the `config/ai.php` env defaults).

## [2.1.0]

### Added

- Structured output format merging for provider output options, so provider-specific output settings combine with the agent's response format instead of replacing it.
- Image attachments for classification with OpenAI, TypeSafe, and OpenRouter: `Classification` questions can now carry images resolved through   `ResolvesInlineImagesTrait` (`PendingClassification`, `ClassificationPrompt`).
- Stop middleware to end agent runs early with a cancelled finish.
- Single retry after a short `Retry-After` delay before failing over (`HandlesFailoverErrorsTrait`), instead of immediately moving to the next provider.
- Classification support in the OpenAI-compatible provider (`OpenAiCompatibleProvider`, `OpenAiCompatibleClassificationGateway`).
- Failure events for model operations: `ImageFailed`, `AudioFailed`, `TranscriptionFailed`, `EmbeddingsFailed`, `RerankingFailed`, `ClassificationFailed`, `StoringFileFailed`, `AddingFileToStoreFailed`, `CreatingStoreFailed`, and `RemovingFileFromStoreFailed`, dispatched from the matching provider traits.
- MariaDB native vector support in the `similarTo` finder (`VectorSearchBehavior`), alongside the existing PostgreSQL `pgvector` support.
- Stop predicate for streaming provider responses: the transport read aborts with `StoppedException` (`StoppableStream`, `WrapsStoppableStreamsTrait`), the stream closes, `StreamableAgentResponse` is marked stopped, and stopped runs never fail over. Bedrock is out of scope.
- Raw HTTP responses on file responses: `FileResponse` and `StoredFileResponse` expose the provider response through `HasRawResponseTrait`.
- Metadata filters for Gemini file search (`GeminiProvider`).
- Size limit for remote files (`Files\UntrustedUrl`).
- Text separator for Anthropic server-tool text in parsed and streamed responses (`ParsesTextResponsesTrait`, `HandlesTextStreamingTrait`).
- Node budget for shared-reference expansion in schema normalization (`SchemaNormalizer`).
- OpenRouter reasoning details replayed with tool calls in follow-up requests.

### Fixed

- Parse Bedrock structured output from JSON answers for models that reject forced tool choice.
- `CopyFile` no longer copies directories and reports missing sources.
- Handle terminal Responses API stream errors and incomplete finish reasons.
- Omit embedding dimensions for Ollama native model dimensions (`OllamaProvider`).
- Decode structured output with unescaped quotes in object keys (`DecodesStructuredOutputTrait`).
- Structured sub-agents now run unstreamed when the parent streams (`AgentTool`).
- Keep the call ID on failed-turn interrupted tool results (`DatabaseConversationStore`).
- Escape HTML in image responses (`ImageResponse`).
- Thought ordering in rebuilt Gemini turns (`MapsMessagesTrait`).

### Changed

- OpenRouter images are now generated through the images endpoint (`OpenRouterProvider`, `OpenRouterGateway`).
- Refreshed Anthropic model defaults; sampling parameters are skipped on new models.
- File and store IDs are now encoded as a single URL path segment (`EncodesResourceIdsTrait` across the Anthropic/OpenAI/OpenRouter file gateways and the OpenAI/Gemini store gateways; Azure inherits).
- Structured prompt returns are now narrowed (`GeneratesTextTrait`, `PromptableTrait`, `functions.php`, Bedrock text gateway).
- Queue callbacks are now packed via the shared `QueuedCallback` format: `PendingDispatch::packCallback()` delegates to `Crustum\Queue\Processor\QueuedCallback::pack()`.
- The plugin manifest is now optional: `crustum/plugin-manifest` moved to a dev dependency (plus a `suggest` entry), the manifest lives in the standalone `AiManifest` provider, and `AiPlugin` no longer implements `ManifestInterface`.
- The queue job processor now extends the shared `CallbackProcessor` and requires `crustum/cakephp-queue` ^1.4.
- Allow `symfony/http-foundation` `^6.0 || ^7.0 || ^8.0` (was `^6.0`). Installing 8.x also requires a `crustum/broadcasting` release that allows it.
- Require `league/flysystem-local` `^3.35` (was `^3.36`).


## [2.0.0]

### Added

- Initial Release
