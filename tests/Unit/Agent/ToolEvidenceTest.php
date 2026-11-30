<?php

use App\Modules\Agent\Answer\FinalAnswerSchema;
use App\Modules\Agent\Answer\Grounding;
use App\Modules\Agent\Answer\PriorGrounding;
use App\Modules\Agent\Conversation\ConversationCostGuard;
use App\Modules\Agent\Loop\AgentLoop;
use App\Modules\Agent\Loop\AgentSettings;
use App\Modules\Agent\Loop\SystemPrompt;
use App\Modules\Agent\Tools\InputValidator;
use App\Modules\Agent\Tools\PendingActionProposal;
use App\Modules\Agent\Tools\SeesEvidence;
use App\Modules\Agent\Tools\Tool;
use App\Modules\Agent\Tools\ToolExecutor;
use App\Modules\Agent\Tools\ToolRegistry;
use App\Modules\Agent\Tools\ToolResult;
use App\Shared\Llm\FakeLlmClient;
use App\Shared\Llm\FakeLlmClock;
use App\Shared\Llm\LlmCostLedger;
use App\Shared\Llm\LlmResponse;
use App\Shared\Llm\LlmTraceContext;
use App\Shared\Llm\StopReason;
use App\Shared\Llm\ToolUseBlock;
use App\Shared\Llm\Usage;

require_once __DIR__.'/Helpers.php';

/** A tool that wants to know which listing ids the conversation has seen, and reports what it was told. */
final class EvidenceStubTool implements SeesEvidence, Tool
{
    /** @var list<int> */
    public static array $told = [];

    public function __construct(private readonly PriorGrounding $evidence = new PriorGrounding) {}

    public function withEvidence(PriorGrounding $evidence): Tool
    {
        return new self($evidence);
    }

    public function name(): string
    {
        return 'needs_evidence';
    }

    public function description(): string
    {
        return 'Needs evidence.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => new stdClass, 'additionalProperties' => false];
    }

    public function execute(array $input): ToolResult
    {
        self::$told = $this->evidence->listingIds;

        return ToolResult::ok('{"ok":true}');
    }
}

beforeEach(function () {
    EvidenceStubTool::$told = [];
});

it('merges the evidence of two sources, without repeating an id', function () {
    $merged = (new PriorGrounding([1, 2]))->with(new PriorGrounding([2, 3]));

    expect($merged->listingIds)->toBe([1, 2, 3]);
});

it('merges what the user wrote, in order', function () {
    $merged = (new PriorGrounding(userTexts: ['first']))->with(new PriorGrounding([1], userTexts: ['second']));

    expect($merged->userTexts)->toBe(['first', 'second'])->and($merged->listingIds)->toBe([1]);
});

it('carries a pending action on a result, and not on an error', function () {
    $proposal = new PendingActionProposal('create_dealer_lead', ['listing_id' => 5], 'Contact the dealer.');

    expect(ToolResult::ok('{}', pendingAction: $proposal)->pendingAction)->toBe($proposal)
        ->and(ToolResult::ok('{}')->pendingAction)->toBeNull()
        ->and(ToolResult::error('no')->pendingAction)->toBeNull();
});

it('hands the evidence it was given to a tool that asks for it', function () {
    $executor = new ToolExecutor(new ToolRegistry([new EvidenceStubTool]), new InputValidator, new RecordingLogger);

    $executor->execute(new ToolUseBlock('t1', 'needs_evidence', []), ['needs_evidence'], new PriorGrounding([4, 9]));

    expect(EvidenceStubTool::$told)->toBe([4, 9]);
});

it('hands no evidence to such a tool when the caller has none', function () {
    $executor = new ToolExecutor(new ToolRegistry([new EvidenceStubTool]), new InputValidator, new RecordingLogger);

    $executor->execute(new ToolUseBlock('t1', 'needs_evidence', []), ['needs_evidence']);

    expect(EvidenceStubTool::$told)->toBe([]);
});

/** @param  list<ToolUseBlock>  $blocks */
function evidenceTurn(array $blocks): LlmResponse
{
    return new LlmResponse($blocks, StopReason::ToolUse, new Usage(1, 1), 'test-model');
}

it('tells such a tool what the earlier turns and the earlier calls of this run returned', function () {
    $search = new StubTool('search', fn (array $input): ToolResult => ToolResult::ok('{"results":[]}', [7]));
    $llm = (new FakeLlmClient)->push(
        evidenceTurn([new ToolUseBlock('t1', 'search', ['n' => 1])]),
        evidenceTurn([new ToolUseBlock('t2', 'needs_evidence', [])]),
        evidenceTurn([new ToolUseBlock('t3', FinalAnswerSchema::TOOL_NAME, ['answer' => 'Done.'])]),
    );
    $registry = new ToolRegistry([$search, new EvidenceStubTool]);
    $logger = new RecordingLogger;
    $loop = new AgentLoop($llm, $registry, new ToolExecutor($registry, new InputValidator, $logger), new InputValidator, new Grounding, new SystemPrompt, new AgentSettings('m', 512, 8, 100000, 30.0, 8), $logger, new LlmTraceContext, new FakeLlmClock, new ConversationCostGuard(new LlmCostLedger));

    $result = $loop->run('go', [], ['search', 'needs_evidence'], new PriorGrounding([3]));

    expect(EvidenceStubTool::$told)->toBe([3, 7])
        ->and($result->toolCalls)->toHaveCount(2);
});
