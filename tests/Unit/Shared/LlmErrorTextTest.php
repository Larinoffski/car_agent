<?php

use App\Shared\Llm\LlmErrorText;
use App\Shared\Llm\LlmServerError;

it('masks an email address and a phone number', function () {
    $text = LlmErrorText::sanitise('Bad request for jane.doe@example.com, call +1 (403) 555-0199 now');

    expect($text)->not->toContain('jane.doe')->not->toContain('example.com')->not->toContain('555')
        ->and($text)->toContain('[email]')->toContain('[number]');
});

it('cuts a long message', function () {
    expect(mb_strlen(LlmErrorText::sanitise(str_repeat('x', 1000))))->toBeLessThanOrEqual(LlmErrorText::MAX_CHARS);
});

it('keeps a short ordinary message as it is', function () {
    expect(LlmErrorText::sanitise('Overloaded, status 529'))->toBe('Overloaded, status 529');
});

it('gives the sanitised message of an LlmException', function () {
    expect(LlmErrorText::of(new LlmServerError('Overloaded for jane.doe@example.com')))->toBe('Overloaded for [email]');
});

it('gives no message for a throwable that is not an LlmException: an HTTP client error echoes the request', function () {
    $e = new RuntimeException('Client error: POST https://api.example/v1/messages resulted in 400, body: {"text":"Anna Petrova, 12 Elm Street, anna.p@mail.example"}');

    expect(LlmErrorText::of($e))->toBeNull();
});
