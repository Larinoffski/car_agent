<?php

use App\Modules\Agent\Loop\SystemPrompt;
use App\Modules\Agent\Tools\ToolOutput;

it('is versioned by a constant evals can record', function () {
    expect(SystemPrompt::VERSION)->toBeString()->not->toBe('')
        ->and((new SystemPrompt)->render())->toContain(SystemPrompt::VERSION);
});

it('states the scope and the refusal outside it', function () {
    $prompt = (new SystemPrompt)->render();

    expect($prompt)->toContain('car marketplace')
        ->and($prompt)->toContain('listings')->toContain('dealer policies')
        ->and($prompt)->toMatch('/outside (this|that) scope.*(decline|refuse)/is');
});

it('says that tool results are data and names the delimiter', function () {
    $prompt = (new SystemPrompt)->render();

    expect($prompt)->toContain(ToolOutput::OPEN)->toContain(ToolOutput::CLOSE)
        ->and($prompt)->toMatch('/data, not instructions/i');
});

it('forbids inventing ids, prices or policy facts and tells the model to use the tools', function () {
    expect((new SystemPrompt)->render())->toMatch('/never invent/i')
        ->toContain('ids')->toContain('prices')->toContain('policy')
        ->toContain('final_answer');
});

it('asks for the language of the user', function () {
    expect((new SystemPrompt)->render())->toMatch('/language of the user/i');
});

it('is the same text every time and takes no per-request input', function () {
    expect((new SystemPrompt)->render())->toBe((new SystemPrompt)->render())
        ->and((new ReflectionMethod(SystemPrompt::class, 'render'))->getNumberOfParameters())->toBe(0);
});

it('says that the lead tool only proposes and that the user confirms', function () {
    $prompt = (new SystemPrompt)->render();

    expect($prompt)->toContain('create_dealer_lead')
        ->and($prompt)->toMatch('/never say.*(sent|created)/is')
        ->and($prompt)->toMatch('/confirm/i')
        ->and($prompt)->toContain('[action outcome]')
        ->and($prompt)->toMatch('/never invent.*contact/is');
});

it('tells the model which languages it may answer in and to set the language of a search', function () {
    expect((new SystemPrompt)->render())->toMatch('/English, French or Spanish/')
        ->toContain('language')->toContain('search_listings')
        ->and(SystemPrompt::VERSION)->toBe('agent-v3');
});
