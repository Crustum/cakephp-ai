# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.5.0]

### Added

- Client-side tools with input pauses: a tool implements `Crustum\Ai\Contracts\RequiresInput` to pause a run for values only the caller may supply. The pause carries the tool's input schema (model-supplied values for caller-only keys are stripped before the call is stored), resumed submissions arrive as `Decision::submit([...])` and are validated against that schema, and a refused submission throws `Crustum\Ai\Approvals\InvalidToolInputException` carrying every pause again while the pauses stay open.
- Client data on tools and approvals: tools return client-side data alongside the model-visible text through `Crustum\Ai\Tools\Response` (`ToolResult::$data`, streamed tool-result events, stored steps, and `data-tool-output` UI parts), and approvals carry a client-render payload via `Approval::required($reason, data: [...])`, surfaced as approval descriptors (`requestReason` in Vercel UI messages, `approvalDescriptor` in the data protocol, `data` on AG-UI interrupts). Client data never reaches the model.
- Tool `Request` data accessors `filled()` (with empty-string semantics, now used by `LoadSkill` instead of a string comparison) and `array()` for single-key/subset access.
- Bedrock env surface in the shipped config: bearer token key, session token, env-backed `use_default_credential_provider` (bool-parsed), `AWS_BEDROCK_REGION` with `AWS_REGION` alias, and assume-role arn/session/duration/external-id keys — the provider already consumed all of these, only the config layer dropped them.
- `Image::fromUpload()` mirroring `Document`/`Video` (PSR-7 stream rewind, client media type and filename preserved); `Base64Audio::fromUpload()` now accepts `UploadedFileInterface` instead of the concrete Laminas type and rewinds the stream, so partially read uploads still yield full content.
- Baking an agent asks about structured output when `--structured` is not given (default no, with the non-interactive EOF fallback through `askChoice`).

### Changed

- The shipped conversations migration now uses `text` with the `TEXT_LONG` limit for the `steps` column (LONGTEXT on MySQL, plain text on other adapters), updated in place in the existing migration and the test schema — no new migration, and already-migrated installs are not altered.
- Env names are read under their documented forms again: Voyage reads `VOYAGEAI_API_KEY` first with `VOYAGE_AI_API_KEY` as fallback (a migrated `.env` no longer silently yields a null key), the embeddings cache store gains the `CACHE_STORE` fallback, and Azure regains its dropped store env with bool parsing. The never-read `OPENROUTER_TIMEOUT`/`OPENAI_TIMEOUT` config keys are removed.
- Boolean env keys are coerced from explicit `false` strings (embeddings cache store and individually, OpenAI store, conversations `generate_title`).
- Dead config keys removed: the whole broadcasting group, `queue.enabled`, and the storage group, including their `.env.example` lines.
- Shipped model defaults aligned with the provider fallbacks they shadowed: Anthropic cheapest `claude-haiku-5-5`, Mistral cheapest `mistral-small-2603`, and Ollama/OpenAI-compatible embedding dimensions use the `0` native-dimensions sentinel (env overrides unchanged).
- Invocation, stream-event, tool-call and fallback message ids are now generated as uuid v7 (`Uuid::v7()`) instead of v4; random storage names and fake-schema examples keep v4.
- Store listing is an optional gateway capability again: the gateway contract carries it as a `@method` docblock note and the provider contract has no listing method, so custom gateways that cannot list files keep working; calling `Store::documents()` on such a gateway fails with a clear `LogicException` instead of an undefined-method error.
- The TestSuite captures all 47 concrete AI events by default (was 35, which made `assertAiEventNotDispatched` pass tautologically for the 12 missing failure/classification events).
- The default `composer test` script now excludes the integration group.
- Architecture/QA housekeeping: remaining src buckets are layered in `structarmed.php` with exclusions cut from 18 to 7 by remapping classes to their dependency layers; the phpstan baseline is wired (the global iterable ignore replaced by path-scoped entries); event names are `NAME` constants on concrete events instead of reflection per construction; dead pending computation removed from `storeApprovalResults`.

### Fixed

- Skills saved with a UTF-8 byte order mark load: `Skill::fromDirectory()` tolerates a BOM before the frontmatter fence.
- `AiJobProcessor` flushes on-demand provider state in a `finally` after each job message (covering success, failure, callbacks and invalid messages on long-lived workers), and at the outermost job only for nested sync dispatches, so an outer job no longer loses providers it built before dispatching an inner job; managers bound without a container (`Ai::setManager()`) are flushed too.
- `PendingDispatch` catch callbacks now fire when dispatch itself fails (logged at error, each callback guarded so the destructor never throws, and sync-mode job failures still fire exactly once) instead of the job silently vanishing at warning level.
- The structured agent bake template uses the `Crustum\JsonSchema` contract types instead of copied Illuminate imports, and the bake test loads the generated class and runs `schema()` so an incompatible declaration fails the test; the confirm prompt accepts uppercase `Y`.
- Failover event DTOs carry their promoted `provider`/`model`/`exception` properties again, `AgentFailedOver` extends `ProviderFailedOver`, and every pending-response dispatch site passes the provider object; event names (`Ai.providerFailedOver`, `Ai.agentFailedOver`) are unchanged.
- `GetFileUrl` no longer fabricates temporary URLs: temporary-URL requests return the explanatory unable-message instead of an unsigned `?expires=` hint, private-visibility files are refused, and path segments are URL-encoded.
- Each generated image gets its own storage name (cached per instance instead of a process-wide static), so multiple images stored in one request no longer overwrite the same file.
- The OpenAI transcription multipart client (file and languages attachments) is built inside the retry closure, so a `Retry-After` retry resends the audio instead of posting JSON without the file.
- Structured `toolResults` include approval-resume results flattened from the resumed message list, not only the current run's steps.
- Malformed UI message parts are skipped in all three Vercel conversion paths (`fromUiMessage`, `toolResultsFrom`, `approvalResponsesFrom`) with `is_array`/`is_string` guards instead of raising `TypeError`; the assistant branch also requires `toolCallId`.
- Approval mismatch is a Cake HTTP 409 exception: `ApprovalMismatchException` extends Cake `HttpException` with default code 409 so the error renderer emits Conflict (its `render()` JSON is kept for manual callers), fixing the non-streaming 500.
- Provider tool closure options are stored as `SerializableClosure` so provider tools survive queue serialization instead of failing with "Serialization of Closure is not allowed".
- OpenRouter default model fallbacks are resolved through a string-guarded helper, so an array config section without a `default` key no longer returns an array from a string-typed method; shipped OpenRouter config uses the nested default shape, flat strings still accepted.
- The paused-row fallback fetch takes the newest assistant row with `LIMIT 1` instead of materializing the whole conversation history on every resume that matches no paused row.
- Filesystem roots are created `0755` instead of world-writable `0777` and tolerate concurrent first-use creation (the dead `mkdir` try/catch is now `@mkdir` with an `is_dir` recheck); `FilesystemTool` resolves its operator once per instance.
- Named disks resolve through the Flysystem registry and unconfigured names fail fast instead of being silently ignored; the registry local fallback is restricted to the `local` name.
- The string `'0'` is accepted as a value instead of being treated as empty (`empty(trim(...))` replaced by blank-equivalent checks across the pending-response constructors, the Vercel gate, and the `Files` guards).
- `StoredMessage::fromArray()` accepts both `created` and `created_at` timestamp keys, so timestamps survive a round trip aligned.
- Stored tool calls now record the arguments the tool actually ran with (result `arguments` overwrite the stored call), including edited approval arguments.
- Streaming bodies are wrapped in `TeeStream` only when `HttpClient.afterSendStream` listeners exist; without listeners the original body passes through unbuffered and seekable.
- `GeneratorStream` rewind stays a no-op at position 0 (the response emitter rewinds once before reading) but throws once bytes were consumed instead of silently discarding the read prefix.
- String pipes resolve through the container: `Pipeline` accepts an injected container (falling back to the Ai-bound one) and class-string pipes, including `Class@method`, resolve via the shared `PipeResolver` (container binding, `Ai::make` autowiring, plain instantiation) with `InvalidArgumentException` on failure; the step loop uses the same resolver.
- The base provider gateway property is nullable and unpromoted (still settable via the legacy three-argument constructor), and gateway traits throw a `LogicException` naming the missing gateway instead of surfacing an uninitialized-typed-property `Error`.
- `InvalidApiKeyException` is no longer failoverable: auth failures surface immediately, carry the provider name and raw response body, and the generic error mapping surfaces the provider `error.message` instead of a bare status code.
- Provider failure messages are masked on the wire: streamed responses emit only the generic terminal error, and the default SSE path logs the real failure server-side before masking.
- MCP server tools are invoked through the container invoker (extra `handle()` parameters resolved from the container, bound MCP request passed explicitly, outer `mcp.request` binding restored afterwards); unsupported crustum bridge values now throw a named `InvalidArgumentException` instead of a raw `TypeError`, and the final server response is returned verbatim including empty text and error flags.
- Nested MCP server-tool dispatch inherits the outer request identity.
- ElevenLabs transcription is sent as multipart form fields (`source_url`) even without a file, instead of falling into the JSON branch; pending attachments are cleared (with the multipart flag) right after the form is built, so a failed send cannot leak file parts into the next post on the same gateway.
- `providerOptions` are merged into the Mistral audio request (previously declared and ignored).
- Unknown Gemini metadata filter types throw `InvalidArgumentException` naming the type instead of emitting a malformed empty filter fragment.
- Conversation cache breakpoints are stamped only on cacheable block types (text/image/document/tool_use/tool_result/search_result), scanning backwards for the newest block without an existing breakpoint, instead of stamping the last block of any type.
- Upload streams are rewound before reading in attachment mapping at all sites (via a shared trait), so an already-read upload stream yields its full content again.
- Bedrock text streams poll the step `stopCheck` predicate between events and throw `StoppedException` when stopped, like the SSE gateways.
- Groq no longer replays streamed reasoning blocks (Groq rejects replayed reasoning fields); the replay hook is overridable in the shared streaming trait.
- Anthropic files and Gemini file/store gateways use their endpoint-specific clients again: the Anthropic files beta (`files-api-2025-04-14`) and no-timeout defaults for Gemini file/store, instead of the shared defaults.
- Store file listings are buffered (`Collection::buffered()`) so a listing can be re-iterated without refetching, and `documents()` fails clearly when the gateway cannot list files.
- Invalid tool input carries HTTP 422: `ValidationException` extends Cake `HttpException` with a 422 default code, `InvalidToolInputException` renders the pauses payload (`{message, errors, approvals}`) for manual callers, and resumes render as pauses.
- Job payloads are guarded on unpack: a missing or corrupt primary payload (including broadcast channels) fails with a named-key `InvalidArgumentException` instead of an `Error` on null.
- `similarTo` requires exactly one non-empty vector source (an empty array counts as not provided) instead of producing an empty SQL literal or opaque embedding errors; `SimilaritySearch` also restores the `get()` fallback for builder-like closure results.
- Tool request validation fails fast with a clear `InvalidArgumentException` for parameterized rules (`max:5`, `in:red,blue`), unknown rule names, and bare Cake rules that require parameters (`inList`, `maxLength`, `minLength`) — directing callers to a configured Cake Validator instance instead of crashing at validate time with a raw vendor `Error`.
- Whitespace-only stringables are treated as blank by `Value::blank()`.
- `Citation` subclasses no longer need to implement `toArray()`: the base class provides a default returning `title`, and `UrlCitation` still overrides it.
- Participant resolution on conversations is memoized per type/id (changing the key re-resolves, id `0` accepted) and `ConversationsTable::loadParticipants()` batch-loads participants with one query per type.
- Broadcast channels are typed `Channel|array` across the agent contract, the promptable trait, and the broadcast job, so invalid values fail at the boundary instead of deep inside streaming.
- Image and citation properties are backed by Cake collections: `ImageList` extends Cake `Collection` (null `first()`/`last()` on empty, ArrayAccess reads kept), and citations use a `CitationCollection` alongside `CollectionInterface`-typed properties.
- TestSuite hardening: `CrustumQueue.sync` is captured on setup and restored on teardown instead of being forced off after the first Feature test; fake tool output matches by call id when the name is known (OpenAI `function_call_output` items carry no name); named tool-output assertions fail closed without name evidence while names resolve by call id from earlier recorded requests and responses; recorded/queued prompts survive `fakeAgent()` re-fake; unmatched fake HTTP requests fail fast with a stray-request exception (opt-in `HttpCapture::allowRealRequests()` restores passthrough) and URL patterns are anchored to the whole URL; path-only fake patterns register unstripped so the documented suffix matching works at both registration and assertion.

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
