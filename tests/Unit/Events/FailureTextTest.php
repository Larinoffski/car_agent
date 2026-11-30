<?php

use App\Shared\Events\EventBusFailure;
use App\Shared\Events\FailureText;
use App\Shared\Events\PoisonMessage;
use Illuminate\Database\QueryException;
use Symfony\Component\Mailer\Exception\TransportException;

/** A PDOException whose code is an SQLSTATE string, as the driver sets it. */
function pdoFailure(string $message, string $sqlState): PDOException
{
    return new class($message, $sqlState) extends PDOException
    {
        public function __construct(string $message, string $sqlState)
        {
            parent::__construct($message);
            $this->code = $sqlState;
        }
    };
}

it('records a query failure by class and SQLSTATE, without the SQL, the bindings or the driver message', function () {
    $failure = new QueryException(
        'pgsql',
        'insert into leads (name, email) values (?, ?)',
        ['Anna Petrova', 'anna.p@mail.example'],
        pdoFailure('SQLSTATE[23505]: Unique violation: Key (email)=(anna.p@mail.example) already exists', '23505'),
    );

    $text = FailureText::of($failure);

    expect($text)->toBe('QueryException (code 23505)');
});

it('records a mailer failure by class only: the message names an address and a subject', function () {
    $failure = new TransportException('Expected response code 250 but got 550 for <anna.p@mail.example>: Request #4 about BMW 320d of Anna Petrova');

    expect(FailureText::of($failure))->toBe('TransportException');
});

it('keeps the sanitised message of the exceptions whose text this codebase writes', function () {
    expect(FailureText::of(new PoisonMessage('The lead 7 of the event does not exist.')))->toBe('PoisonMessage: The lead 7 of the event does not exist.')
        ->and(FailureText::of(new EventBusFailure('RabbitMQ returned event [e1] as unroutable: NO_ROUTE.')))->toContain('EventBusFailure: RabbitMQ returned event')
        ->and(FailureText::of(new PoisonMessage('Not an event of jane@buyer.example')))->toBe('PoisonMessage: Not an event of [email]');
});

it('cuts a long message', function () {
    expect(mb_strlen(FailureText::of(new PoisonMessage(str_repeat('x', 1000)))))->toBeLessThanOrEqual(FailureText::MAX_CHARS);
});
