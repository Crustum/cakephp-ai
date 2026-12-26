<?php
declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    // Where to scan: `Source` with empty paths = read composer.json PSR-4 mappings
    // (src/ + tests/). The PHPUnit extension relies on this layer to know what to
    // analyse; the CLI (`analyze src`) passes the path explicitly instead.
    ->layer('Source', [])
    // Wire-protocol adapters in both directions (request adapters and the
    // streaming protocols consuming them) share one role and are co-located
    // here. Registered before Foundation so the two protocol classes win over
    // the broad Streaming glob below (first-match wins).
    ->layerPattern('Protocols', [
        '/^Crustum\\\\Ai\\\\(AgentUserInteraction|Vercel)(\\\\.*)?$/',
        '/^Crustum\\\\Ai\\\\Streaming\\\\Protocols\\\\(AgentUserInteractionProtocol|VercelDataProtocol)$/',
    ])
    // Foundation is resolved first (first-match wins), so shared value types that
    // physically live in domain folders are pulled down to the leaf here.
    ->layerPattern('Foundation', [
        '/^Crustum\\\\Ai\\\\(Contracts|Enums|Exception|Messages|Responses|Schema|Streaming|Support|Utility|Attributes|Registry)(\\\\.*)?$/',
        '/^Crustum\\\\Ai\\\\Tools\\\\Request$/',
        '/^Crustum\\\\Ai\\\\Approvals\\\\(Approval|Decision|Decisions)$/',
        '/^Crustum\\\\Ai\\\\Prompts\\\\(AgentPrompt|Prompt)$/',
        '/^Crustum\\\\Ai\\\\Gateway\\\\(StepContext|StepResponse|StepResult|TextGenerationOptions)$/',
        '/^Crustum\\\\Ai\\\\Providers\\\\Tools\\\\(ProviderTool|CodeExecution|FileSearch|FileSearchQuery|ToolSearch|WebFetch|WebSearch)$/',
        // Leaf transport contracts/DTOs/streams with no deps above Foundation.
        '/^Crustum\\\\Ai\\\\Http\\\\Contract\\\\.*$/',
        '/^Crustum\\\\Ai\\\\Http\\\\Response$/',
        '/^Crustum\\\\Ai\\\\Http\\\\Stream\\\\.*$/',
        // Classification DTOs bound only to contracts; skill parser; zero-dep traits.
        '/^Crustum\\\\Ai\\\\Classification\\\\(Boolean|Choice|Score)$/',
        '/^Crustum\\\\Ai\\\\Skills\\\\Skill$/',
        '/^Crustum\\\\Ai\\\\Trait\\\\(ConditionableTrait|InteractsWithApprovalsTrait|JoinsReasoningTrait|StorableTrait)$/',
        // Root step DTO shared by gateway loop and middleware.
        '/^Crustum\\\\Ai\\\\PendingStep$/',
    ])
    // Public static entrypoints (root FQCN kept for DX; layer is Facades, not Plugin).
    // `Files` stays with the Files layer — DTOs/traits call `Files::put()` / etc.
    // `Ai` is intentionally unregistered: every layer calls Ai::manager(); unregistered
    // classes are treated as external, so refs to it never fail the ruleset.
    ->layerPattern('Facades', [
        '/^Crustum\\\\Ai\\\\(AiManager|Audio|Classification|Collections|Embeddings|Image|Reranking|Text|Transcription)$/',
        // Decision helper delegates to the Classification facade, so it sits with it.
        '/^Crustum\\\\Ai\\\\Classification\\\\CollectionChoice$/',
    ])
    // Vector-store entry + entity (same idea as root Files with the Files layer).
    ->layerPattern('Stores', '/^Crustum\\\\Ai\\\\Stores?$/')
    // Root agent classes live beside facades on disk but belong with Agents.
    ->layerPattern('Agents', [
        '/^Crustum\\\\Ai\\\\Agents\\\\.*$/',
        '/^Crustum\\\\Ai\\\\(AnonymousAgent|StructuredAnonymousAgent)$/',
        // Agent-authoring trait consumed by agent classes.
        '/^Crustum\\\\Ai\\\\Trait\\\\PromptableTrait$/',
    ])
    ->layerPattern('PendingResponses', [
        '/^Crustum\\\\Ai\\\\(PendingResponses|Job|Queue)(\\\\.*)?$/',
        '/^Crustum\\\\Ai\\\\FakePendingDispatch$/',
    ])
    // Bootstrap only — not the modality facades. The standalone manifest
    // provider is convention-discovered wiring, so it sits with the plugin.
    ->layerPattern('Plugin', [
        '/^Crustum\\\\Ai\\\\AiPlugin$/',
        '/^Crustum\\\\Ai\\\\Command\\\\.*$/',
        '/^Crustum\\\\Ai\\\\Manifest\\\\AiManifest$/',
    ])
    ->layerPattern('Event', '/^Crustum\\\\Ai\\\\Event\\\\.*$/')
    ->layerPattern('RunContext', '/^Crustum\\\\Ai\\\\Gateway\\\\RunContext$/')
    ->layerPattern('Gateway', [
        '/^Crustum\\\\Ai\\\\Gateway\\\\.*$/',
        // Fake-mode traits driving the fake gateways from pending responses.
        '/^Crustum\\\\Ai\\\\Trait\\\\InteractsWithFake.*Trait$/',
    ])
    // Concrete HTTP client factory/adapter only; contracts, response DTO and
    // streams are Foundation leaves (see patterns above).
    ->layerPattern('Http', '/^Crustum\\\\Ai\\\\Http\\\\.*$/')
    ->layerPattern('Providers', [
        '/^Crustum\\\\Ai\\\\Providers\\\\.*$/',
        // Provider-side conversation remembering trait used by provider classes.
        '/^Crustum\\\\Ai\\\\Trait\\\\RemembersConversationsTrait$/',
    ])
    ->layerPattern('Files', '/^Crustum\\\\Ai\\\\(Files|Filesystem)(\\\\.*)?$/')
    ->layerPattern('Storage', '/^Crustum\\\\Ai\\\\Storage(\\\\.*)?$/')
    ->layerPattern('Middleware', '/^Crustum\\\\Ai\\\\(Middleware|Pipeline)\\\\.*$/')
    ->layerPattern('Model', [
        '/^Crustum\\\\Ai\\\\Model\\\\.*$/',
        // Persistence type used by the conversation-messages table.
        '/^Crustum\\\\Ai\\\\Database\\\\Type\\\\UnescapedJsonType$/',
    ])
    ->layerPattern('Tools', '/^Crustum\\\\Ai\\\\Tools\\\\.*$/')
    ->layerPattern('Mcp', '/^Crustum\\\\Ai\\\\Mcp\\\\.*$/')
    ->layerPattern('Prompts', '/^Crustum\\\\Ai\\\\Prompts\\\\.*$/')
    ->layerPattern('Approvals', '/^Crustum\\\\Ai\\\\Approvals\\\\.*$/')
    ->layerPattern('TestSuite', '/^Crustum\\\\Ai\\\\TestSuite\\\\.*$/')
    // `+Layer` = that layer + its allowed deps (Cake +Cache/+Utility).
    // Spine: Foundation ← Approvals ← Prompts.
    // Do not use +Event until Event is Foundation-only.
    ->ruleset([
        'Foundation' => ['RunContext'],
        'RunContext' => ['Foundation', 'Event'],
        'Approvals' => ['Foundation'],
        'Model' => ['Approvals', 'Foundation'],
        'Prompts' => ['+Approvals'],
        'Files' => ['Model', '+Prompts', 'PendingResponses', 'Http'],
        'Tools' => ['Files', 'Foundation'],
        'Mcp' => ['Tools', 'Foundation'],
        'Middleware' => ['+Prompts', 'Model', 'RunContext'],
        'Stores' => ['Files', 'Foundation'],
        'Storage' => ['Foundation', 'Model', 'Approvals', 'Files'],
        'Http' => ['Foundation'],
        'Protocols' => ['Foundation', 'Approvals', 'Files', 'Model'],
        'Gateway' => ['+Tools', '+Prompts', 'Stores', 'Event', 'RunContext', 'Http'],
        'Providers' => ['+Gateway', 'Middleware', 'Model', 'Event', 'Mcp'],
        'Event' => ['Providers', '+Prompts', 'Stores'],
        'PendingResponses' => ['+Providers'],
        'Agents' => ['+Providers', '+PendingResponses', 'Protocols'],
        'Facades' => ['+Agents', '+Storage'],
        'Plugin' => ['+Facades'],
        'TestSuite' => ['+Facades', 'Http'],
    ])
    // Root Files entry returns FakeFileGateway from fake(); DTOs stay Files-only via ruleset.
    ->skipClassViolation('Crustum\\Ai\\Files', 'Crustum\\Ai\\Gateway\\FakeFileGateway')
    // Root Stores entry returns FakeStoreGateway from fake().
    ->skipClassViolation('Crustum\\Ai\\Stores', 'Crustum\\Ai\\Gateway\\FakeStoreGateway')
    // Contracts / Foundation tools typed against Store entity.
    ->skipClassViolation('Crustum\\Ai\\Contracts\\Providers\\StoreProvider', 'Crustum\\Ai\\Store')
    ->skipClassViolation('Crustum\\Ai\\Contracts\\Gateway\\StoreGateway', 'Crustum\\Ai\\Store')
    ->skipClassViolation('Crustum\\Ai\\Providers\\Tools\\FileSearch', 'Crustum\\Ai\\Store')
    // Support helper iterates the Reranking facade.
    ->skipClassViolation('Crustum\\Ai\\Support\\AiCollection', 'Crustum\\Ai\\Reranking')
    // Vector search behavior generates embeddings for similarity queries.
    ->skipClassViolation('Crustum\\Ai\\Model\\Behavior\\VectorSearchBehavior', 'Crustum\\Ai\\Embeddings')
    // Value wrapper delegates to the Text facade.
    ->skipClassViolation('Crustum\\Ai\\Support\\TextStringable', 'Crustum\\Ai\\Text')
    // Contracts reference the orchestration DTO they drive.
    ->skipClassViolation('Crustum\\Ai\\Contracts\\Providers\\TextProvider', 'Crustum\\Ai\\Gateway\\TextGenerationLoop')
    ->skipClassViolation('Crustum\\Ai\\Contracts\\Files\\TranscribableAudio', 'Crustum\\Ai\\PendingResponses\\PendingTranscriptionGeneration')
    ->skipClassViolation('Crustum\\Ai\\Streaming\\Protocols\\AgentUserInteractionProtocol', 'Crustum\\Ai\\Approvals\\ApprovalMismatchException')
    ->skipClassViolation('Crustum\\Ai\\Contracts\\PaginatesConversations', 'Crustum\\Ai\\Storage\\ConversationCursor')
    ->skipClassViolation('Crustum\\Ai\\Contracts\\PaginatesConversations', 'Crustum\\Ai\\Storage\\ConversationMessagePage')
    // Step DTO resolves tool display names through the tool naming registry.
    ->skipClassViolation('Crustum\\Ai\\PendingStep', 'Crustum\\Ai\\Tools\\ToolNameResolver')
    // Collection helper delegates decide() to the facade-backed choice helper.
    ->skipClassViolation('Crustum\\Ai\\Support\\AiCollection', 'Crustum\\Ai\\Classification\\CollectionChoice')
    // Conversation middleware reuses the providers' remembering trait.
    ->skipClassViolation('Crustum\\Ai\\Middleware\\RememberConversation', 'Crustum\\Ai\\Trait\\RemembersConversationsTrait')
    // Title generation runs as its own agent run from inside the conversation middleware.
    ->skipClassViolation('Crustum\\Ai\\Middleware\\RememberConversation', 'Crustum\\Ai\\Agents\\ConversationTitleAgent')
    // Parent-invocation linkage for the title run travels through the gateway-owned tracker.
    ->skipClassViolation('Crustum\\Ai\\Middleware\\RememberConversation', 'Crustum\\Ai\\Gateway\\ParentInvocation')
    ;
